/*
 * BetterViaBedrock - BetterPMMP's Java bridge, a plugin for ViaProxy.
 * GPL-3.0-or-later. Powered by ViaProxy, ViaVersion and ViaBedrock (GPL-3.0); their licences and credits apply.
 */
package net.betterpmmp.bridge.java26_4;

import com.viaversion.viaversion.api.Via;
import com.viaversion.viaversion.api.protocol.version.ProtocolVersion;
import net.raphimc.viaproxy.ViaProxy;
import net.raphimc.viaproxy.plugins.events.ConnectEvent;
import net.raphimc.viaproxy.plugins.events.ViaProxyLoadedEvent;

import com.viaversion.viaversion.api.type.Types;
import io.netty.buffer.ByteBuf;
import io.netty.channel.ChannelHandlerContext;
import io.netty.channel.ChannelInboundHandlerAdapter;
import net.raphimc.viaproxy.plugins.events.Client2ProxyChannelInitializeEvent;
import net.raphimc.viaproxy.plugins.events.types.ITyped;
import net.raphimc.viaproxy.proxy.session.ProxyConnection;

import java.util.function.Consumer;
import java.util.logging.Level;
import java.util.logging.Logger;

/**
 * Lets Java 26.4 (protocol 778) join while ViaVersion does not support it yet. As soon as a ViaVersion
 * with its own 26.4 support is loaded, this steps aside.
 */
public final class Java26_4 {

    public static final int PROTOCOL = 778;
    private static final String HOOK = "betterpmmp-login-26_4";
    private static final Logger LOGGER = Logger.getLogger("BetterViaBedrock");
    private static boolean active;

    private Java26_4() {
    }

    public static void init() {
        if (ProtocolVersion.isRegistered(PROTOCOL)) {
            LOGGER.info("[BetterViaBedrock] ViaVersion supports Java 26.4 itself");
            PacketGuard26_4.init();
            return;
        }
        final ProtocolVersion version = ProtocolVersion.register(PROTOCOL, "26.4");
        active = true;
        ViaProxy.EVENT_MANAGER.registerRunnable(() -> {
            try {
                Via.getManager().getProtocolManager().registerProtocol(new Protocol26_3To26_4(), version, ProtocolVersion.v26_3);
                LOGGER.info("[BetterViaBedrock] Java 26.4 (protocol 778) enabled");
            } catch (Throwable e) {
                active = false;
                LOGGER.log(Level.WARNING, "[BetterViaBedrock] Java 26.4 support could not be enabled", e);
            }
        }, ViaProxyLoadedEvent.class);
        // ViaProxy puts ViaVersion in front of its own code ("via-codec"), which turns the 26.4 client into a
        // 26.3 one with Protocol26_3To26_4. The login, however, must be answered in 26.4: watch the handshake
        // in front of the ViaVersion codec and keep a login hook there for 778 clients.
        ViaProxy.EVENT_MANAGER.registerConsumer((Consumer<Client2ProxyChannelInitializeEvent>) event -> {
            if (!active || event.getType() != ITyped.Type.POST || event.isLegacyPassthrough() || event.getChannel().pipeline().get("via-codec") == null) {
                return;
            }
            event.getChannel().pipeline().addBefore("via-codec", HOOK, new ChannelInboundHandlerAdapter() {
                @Override
                public void channelRead(final ChannelHandlerContext ctx, final Object msg) throws Exception {
                    if (msg instanceof ByteBuf buf) {
                        final int start = buf.readerIndex();
                        try {
                            final int id = Types.VAR_INT.readPrimitive(buf);
                            final int protocol = Types.VAR_INT.readPrimitive(buf);
                            buf.readerIndex(start);
                            if (id == 0 && protocol == PROTOCOL) {
                                LOGGER.info("[BetterViaBedrock] [26.4 " + ctx.channel().remoteAddress() + "] Java 26.4 client connected");
                                ctx.pipeline().replace(this, HOOK, new Login26_4.RawHook());
                                ctx.fireChannelRead(msg);
                                return;
                            }
                        } catch (RuntimeException ignored) {
                            buf.readerIndex(start);
                        }
                    }
                    ctx.pipeline().remove(this);
                    ctx.fireChannelRead(msg);
                }
            });
        }, Client2ProxyChannelInitializeEvent.class);
        ViaProxy.EVENT_MANAGER.registerConsumer((Consumer<ConnectEvent>) event -> {
            final ProxyConnection connection = event.getProxyConnection();
            if (connection.getC2P().pipeline().get(HOOK) instanceof Login26_4.RawHook hook) {
                Login26_4.install(connection, hook);
            }
        }, ConnectEvent.class);
    }
}
