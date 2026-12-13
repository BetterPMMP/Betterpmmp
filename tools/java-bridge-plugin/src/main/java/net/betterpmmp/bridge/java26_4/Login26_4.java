/*
 * BetterViaBedrock - BetterPMMP's Java bridge, a plugin for ViaProxy.
 * GPL-3.0-or-later. Powered by ViaProxy, ViaVersion and ViaBedrock (GPL-3.0); their licences and credits apply.
 */
package net.betterpmmp.bridge.java26_4;

import com.mojang.authlib.GameProfile;
import com.mojang.authlib.yggdrasil.ProfileResult;
import com.viaversion.viaversion.api.type.Types;
import io.netty.buffer.ByteBuf;
import io.netty.buffer.Unpooled;
import io.netty.channel.ChannelDuplexHandler;
import io.netty.channel.ChannelFutureListener;
import io.netty.channel.ChannelHandlerContext;
import io.netty.channel.ChannelPromise;
import net.raphimc.netminecraft.constants.ConnectionState;
import net.raphimc.netminecraft.constants.MCPipeline;
import net.raphimc.netminecraft.packet.Packet;
import net.raphimc.netminecraft.packet.UnknownPacket;
import net.raphimc.netminecraft.packet.impl.login.C2SLoginHelloPacket;
import net.raphimc.netminecraft.packet.impl.login.S2CLoginGameProfilePacket;
import net.raphimc.viaproxy.ViaProxy;
import net.raphimc.viaproxy.plugins.events.ClientLoggedInEvent;
import net.raphimc.viaproxy.plugins.events.ShouldVerifyOnlineModeEvent;
import net.raphimc.viaproxy.proxy.external_interface.AuthLibServices;
import net.raphimc.viaproxy.proxy.external_interface.ExternalInterface;
import net.raphimc.viaproxy.proxy.packethandler.PacketHandler;
import net.raphimc.viaproxy.proxy.session.ProxyConnection;

import javax.crypto.Cipher;
import javax.crypto.KeyAgreement;
import javax.crypto.Mac;
import javax.crypto.spec.IvParameterSpec;
import javax.crypto.spec.SecretKeySpec;
import java.io.ByteArrayOutputStream;
import java.nio.ByteBuffer;
import java.nio.charset.StandardCharsets;
import java.security.KeyFactory;
import java.security.KeyPair;
import java.security.KeyPairGenerator;
import java.security.MessageDigest;
import java.security.PublicKey;
import java.security.SecureRandom;
import java.security.spec.NamedParameterSpec;
import java.security.spec.X509EncodedKeySpec;
import java.util.Arrays;
import java.util.List;
import java.util.Random;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * The Java 26.4 login, which replaced the RSA handshake: X25519 key exchange, keys derived with HKDF-SHA256,
 * an integrity signature from the client, AES/CFB8 streams with their own IVs, and "connection options"
 * packets that switch encryption and compression on at agreed points:
 * <ol>
 *     <li>client Hello; server Key (salt, server name, X25519 key, authenticate),</li>
 *     <li>client Key (X25519 key, 32 byte HMAC over both keys); the server checks the session with
 *     the Mojang session server (server id = keys authentication digest),</li>
 *     <li>server ApplyOptions(encryption); client OptionsApplied; both encrypt from then on,</li>
 *     <li>server SetupCompression(threshold) and LoginFinished(..., options = compression);
 *     client LoginAcknowledged; both compress from then on.</li>
 * </ol>
 * ViaProxy itself only knows the old handshake, so this handler takes over the client side of the login
 * for 26.4 clients and then continues ViaProxy's normal flow.
 */
public final class Login26_4 extends PacketHandler {

    private static final ExecutorService AUTH_EXECUTOR = Executors.newCachedThreadPool();
    private static final SecureRandom RANDOM = new SecureRandom();
    private static final String SERVER_NAME = "server";
    private static final int PROTOCOL = 778;
    private static final byte FLAG_ENCRYPTION = 1;
    private static final byte FLAG_COMPRESSION = 2;

    // login packet ids (26.4)
    private static final int C_KEY = 0x01;
    private static final int C_COMPRESSION = 0x03;
    private static final int C_LOGIN_FINISHED = 0x02;
    private static final int C_APPLY_OPTIONS = 0x06;
    private static final int S_KEY = 0x01;
    private static final int S_LOGIN_ACK = 0x03;
    private static final int S_OPTIONS_APPLIED = 0x05;

    private KeyPair keyPair;
    private long salt;
    private String clientName;
    private byte[] streamServerToClient;
    private byte[] streamClientToServer;
    private IvParameterSpec ivServerToClient;
    private IvParameterSpec ivClientToServer;
    private int pendingCompression = -1;

    static final java.util.logging.Logger LOG = java.util.logging.Logger.getLogger("BetterViaBedrock");

    void log(final String message) {
        LOG.info("[BetterViaBedrock] [26.4 " + this.proxyConnection.getC2P().remoteAddress() + (this.clientName != null ? " " + this.clientName : "") + "] " + message);
    }

    public Login26_4(final ProxyConnection proxyConnection) {
        super(proxyConnection);
    }

    /**
     * Puts the 26.4 login in place for a client whose handshake said 778 (see {@link Java26_4}): replaces
     * ViaProxy's compression handler and runs in front of its login handler.
     */
    public static void install(final ProxyConnection connection, final RawHook hook) {
        final List<PacketHandler> handlers = connection.getPacketHandlers();
        handlers.removeIf(h -> h.getClass().getSimpleName().equals("CompressionPacketHandler"));
        final Login26_4 login = new Login26_4(connection);
        int index = 0;
        for (int i = 0; i < handlers.size(); i++) {
            if (handlers.get(i).getClass().getSimpleName().equals("LoginPacketHandler")) {
                index = i;
                break;
            }
        }
        handlers.add(index, login);
        hook.login = login;
    }

    /** ViaProxy moved these settings into "frontend" in newer builds; ask whichever exists. */
    private static Object config(final String newName, final String oldName) {
        final Object config = ViaProxy.getConfig();
        try {
            final Object frontend = config.getClass().getMethod("getFrontend").invoke(config);
            return frontend.getClass().getMethod(newName).invoke(frontend);
        } catch (ReflectiveOperationException ignored) {
        }
        try {
            return config.getClass().getMethod(oldName).invoke(config);
        } catch (ReflectiveOperationException e) {
            throw new IllegalStateException("ViaProxy config has neither " + newName + " nor " + oldName, e);
        }
    }

    static boolean onlineMode() {
        return (Boolean) config("isOnlineMode", "isProxyOnlineMode");
    }

    static int compressionThreshold() {
        return (Integer) config("getCompressionThreshold", "getCompressionThreshold");
    }

    @Override
    public boolean handleC2P(final Packet packet, final List<ChannelFutureListener> listeners) throws Exception {
        if (packet instanceof C2SLoginHelloPacket hello) {
            this.clientName = hello.name;
            this.log("login hello");
            if (!onlineMode() || ViaProxy.EVENT_MANAGER.call(new ShouldVerifyOnlineModeEvent(this.proxyConnection)).isCancelled()) {
                this.log("offline mode login");
                return true; // offline: ViaProxy's own login handler continues
            }
            this.proxyConnection.setLoginHelloPacket(hello);
            this.proxyConnection.setGameProfile(new GameProfile(hello.uuid != null ? hello.uuid : java.util.UUID.nameUUIDFromBytes(("OfflinePlayer:" + hello.name).getBytes(StandardCharsets.UTF_8)), hello.name));

            final KeyPairGenerator generator = KeyPairGenerator.getInstance("XDH");
            generator.initialize(NamedParameterSpec.X25519, RANDOM);
            this.keyPair = generator.generateKeyPair();
            this.salt = RANDOM.nextLong();

            final ByteBuf data = Unpooled.buffer();
            data.writeLong(this.salt);
            Types.STRING.write(data, SERVER_NAME);
            final byte[] key = this.keyPair.getPublic().getEncoded();
            Types.VAR_INT.writePrimitive(data, key.length);
            data.writeBytes(key);
            data.writeBoolean(true); // authenticate
            this.sendRaw(C_KEY, data);
            this.log("sent key exchange");
            return false;
        }
        return true;
    }

    @Override
    public boolean handleP2S(final Packet packet, final List<ChannelFutureListener> listeners) {
        if (packet instanceof S2CLoginGameProfilePacket) {
            final int threshold = compressionThreshold();
            if (threshold > -1) {
                final ByteBuf data = Unpooled.buffer();
                Types.VAR_INT.writePrimitive(data, threshold);
                this.sendRaw(C_COMPRESSION, data);
                this.pendingCompression = threshold;
            }
        }
        return true;
    }

    private void sendRaw(final int id, final ByteBuf data) {
        final byte[] bytes = new byte[data.readableBytes()];
        data.readBytes(bytes);
        data.release();
        this.proxyConnection.getC2P().writeAndFlush(new UnknownPacket(id, bytes)).addListener(ChannelFutureListener.FIRE_EXCEPTION_ON_FAILURE);
    }

    /** Client Key packet: derive the session keys, check the client's signature, then the Mojang session. */
    private void onClientKey(final byte[] clientKeyBytes, final byte[] signature) throws Exception {
        if (this.keyPair == null || this.clientName == null) {
            this.proxyConnection.kickClient("§cUnexpected key packet");
            return;
        }
        final Crypto26_4.Session session = Crypto26_4.derive(this.keyPair, clientKeyBytes, this.salt, SERVER_NAME, this.clientName, PROTOCOL);
        if (!MessageDigest.isEqual(session.integrity(), signature)) {
            this.log("invalid key signature");
            this.proxyConnection.kickClient("§cInvalid key signature!");
            return;
        }
        this.streamServerToClient = session.serverToClientKey();
        this.streamClientToServer = session.clientToServerKey();
        this.ivServerToClient = new IvParameterSpec(session.serverToClientIv());
        this.ivClientToServer = new IvParameterSpec(session.clientToServerIv());
        final String serverId = session.serverId();

        final String name = this.clientName;
        AUTH_EXECUTOR.submit(() -> {
            try {
                final ProfileResult result = AuthLibServices.SESSION_SERVICE.hasJoinedServer(name, serverId, null);
                if (result == null) {
                    this.proxyConnection.kickClient("§cInvalid session! Please restart minecraft (and the launcher) and try again.");
                    return;
                }
                this.proxyConnection.setGameProfile(result.profile());
                this.log("Mojang session ok");
            } catch (net.raphimc.viaproxy.proxy.util.CloseAndReturn ignored) {
                return;
            } catch (Throwable e) {
                try {
                    this.proxyConnection.kickClient("§cFailed to authenticate with Mojang servers! Please try again later.");
                } catch (Throwable ignored) {
                }
                return;
            }
            this.proxyConnection.getC2P().eventLoop().execute(() -> {
                final ByteBuf data = Unpooled.buffer();
                data.writeByte(FLAG_ENCRYPTION);
                this.sendRaw(C_APPLY_OPTIONS, data);
            });
        });
    }

    /** OptionsApplied: switch encryption on and continue ViaProxy's login (connect to the server). */
    private void onOptionsApplied(final ChannelHandlerContext ctx) throws Exception {
        if (this.streamServerToClient == null) {
            return;
        }
        final Cipher encrypt = Cipher.getInstance("AES/CFB8/NoPadding");
        encrypt.init(Cipher.ENCRYPT_MODE, new SecretKeySpec(this.streamServerToClient, "AES"), this.ivServerToClient);
        final Cipher decrypt = Cipher.getInstance("AES/CFB8/NoPadding");
        decrypt.init(Cipher.DECRYPT_MODE, new SecretKeySpec(this.streamClientToServer, "AES"), this.ivClientToServer);
        final String before = ctx.pipeline().get(MCPipeline.ENCRYPTION_HANDLER_NAME) != null ? MCPipeline.ENCRYPTION_HANDLER_NAME : MCPipeline.SIZER_HANDLER_NAME;
        ctx.pipeline().addBefore(before, "betterpmmp-crypt-26_4", new CipherHandler(encrypt, decrypt));
        this.streamServerToClient = null;
        this.streamClientToServer = null;

        ViaProxy.EVENT_MANAGER.call(new ClientLoggedInEvent(this.proxyConnection));
        ExternalInterface.fillPlayerData(this.proxyConnection);
        this.log("encryption on, connecting to the server");
        this.proxyConnection.getChannel().writeAndFlush(this.proxyConnection.getLoginHelloPacket()).addListener(ChannelFutureListener.FIRE_EXCEPTION_ON_FAILURE);
    }

    /** Sits in front of ViaProxy's packet codec while the 26.4 client logs in. */
    /** Sits between ViaProxy's decompression and its ViaVersion codec while a 26.4 client logs in. */
    public static final class RawHook extends ChannelDuplexHandler {

        @Override
        public void exceptionCaught(final ChannelHandlerContext ctx, final Throwable cause) throws Exception {
            LOG.log(java.util.logging.Level.WARNING, "[BetterViaBedrock] [26.4 " + ctx.channel().remoteAddress() + "] error during login", cause);
            super.exceptionCaught(ctx, cause);
        }

        @Override
        public void channelInactive(final ChannelHandlerContext ctx) throws Exception {
            LOG.info("[BetterViaBedrock] [26.4 " + ctx.channel().remoteAddress() + "] connection closed during login");
            super.channelInactive(ctx);
        }

        Login26_4 login;

        @Override
        public void channelRead(final ChannelHandlerContext ctx, final Object msg) throws Exception {
            if (!(msg instanceof ByteBuf buf) || this.login == null || this.login.proxyConnection.getC2pConnectionState() != ConnectionState.LOGIN) {
                super.channelRead(ctx, msg);
                return;
            }
            final int start = buf.readerIndex();
            final int id = Types.VAR_INT.readPrimitive(buf);
            if (id == S_KEY) {
                try {
                    final byte[] key = new byte[Types.VAR_INT.readPrimitive(buf)];
                    buf.readBytes(key);
                    final byte[] signature = new byte[32];
                    buf.readBytes(signature);
                    this.login.onClientKey(key, signature);
                } finally {
                    buf.release();
                }
                return;
            }
            if (id == S_OPTIONS_APPLIED) {
                buf.release();
                this.login.onOptionsApplied(ctx);
                return;
            }
            buf.readerIndex(start);
            super.channelRead(ctx, msg);
            if (id == S_LOGIN_ACK) {
                if (this.login.pendingCompression > -1) {
                    this.login.proxyConnection.getC2P().attr(MCPipeline.COMPRESSION_THRESHOLD_ATTRIBUTE_KEY).set(this.login.pendingCompression);
                }
                ctx.pipeline().remove(this);
            }
        }

        @Override
        public void write(final ChannelHandlerContext ctx, final Object msg, final ChannelPromise promise) throws Exception {
            if (msg instanceof ByteBuf buf && this.login != null && this.login.proxyConnection.getC2pConnectionState() == ConnectionState.LOGIN) {
                final int start = buf.readerIndex();
                final int id = Types.VAR_INT.readPrimitive(buf);
                buf.readerIndex(start);
                if (id == C_LOGIN_FINISHED) {
                    // 26.4 added the connection options to apply after LoginAcknowledged
                    final ByteBuf out = ctx.alloc().buffer(buf.readableBytes() + 1);
                    out.writeBytes(buf);
                    out.writeByte(this.login.pendingCompression > -1 ? FLAG_COMPRESSION : 0);
                    this.login.log("login finished");
                    buf.release();
                    super.write(ctx, out, promise);
                    return;
                }
            }
            super.write(ctx, msg, promise);
        }
    }

    /** AES/CFB8 with the 26.4 keys and IVs, closest to the socket. */
    private static final class CipherHandler extends ChannelDuplexHandler {
        private final Cipher encrypt;
        private final Cipher decrypt;

        CipherHandler(final Cipher encrypt, final Cipher decrypt) {
            this.encrypt = encrypt;
            this.decrypt = decrypt;
        }

        @Override
        public void channelRead(final ChannelHandlerContext ctx, final Object msg) throws Exception {
            if (msg instanceof ByteBuf buf) {
                try {
                    final byte[] in = new byte[buf.readableBytes()];
                    buf.readBytes(in);
                    ctx.fireChannelRead(Unpooled.wrappedBuffer(this.decrypt.update(in)));
                } finally {
                    buf.release();
                }
                return;
            }
            super.channelRead(ctx, msg);
        }

        @Override
        public void write(final ChannelHandlerContext ctx, final Object msg, final ChannelPromise promise) throws Exception {
            if (msg instanceof ByteBuf buf) {
                try {
                    final byte[] in = new byte[buf.readableBytes()];
                    buf.readBytes(in);
                    ctx.write(Unpooled.wrappedBuffer(this.encrypt.update(in)), promise);
                } finally {
                    buf.release();
                }
                return;
            }
            super.write(ctx, msg, promise);
        }
    }
}
