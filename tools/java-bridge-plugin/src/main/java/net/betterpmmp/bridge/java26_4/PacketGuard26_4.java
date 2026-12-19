/*
 * BetterViaBedrock - BetterPMMP's Java bridge, a plugin for ViaProxy.
 * GPL-3.0-or-later. Powered by ViaProxy, ViaVersion and ViaBedrock (GPL-3.0); their licences and credits apply.
 */
package net.betterpmmp.bridge.java26_4;

import com.viaversion.viaversion.api.connection.UserConnection;
import com.viaversion.viaversion.api.type.Types;
import io.netty.buffer.ByteBuf;
import io.netty.buffer.ByteBufUtil;
import io.netty.channel.ChannelHandlerContext;
import io.netty.channel.ChannelOutboundHandlerAdapter;
import io.netty.channel.ChannelPromise;
import net.raphimc.netminecraft.constants.ConnectionState;
import net.raphimc.viaproxy.ViaProxy;
import net.raphimc.viaproxy.plugins.events.Client2ProxyChannelInitializeEvent;
import net.raphimc.viaproxy.plugins.events.types.ITyped;
import net.raphimc.viaproxy.proxy.session.ProxyConnection;

import java.nio.charset.StandardCharsets;
import java.util.function.Consumer;
import java.util.logging.Logger;

/**
 * Java 26.4.1 kicks with "set_held_slot was larger than I expected" when a packet arrives under the
 * set_held_slot id (108) that is really something else: 108 is set_objective (scoreboard) in 26.3. This
 * checks set_held_slot right before it leaves for a 26.4/26.4.1 client: a scoreboard objective gets its
 * 26.4 id (109), anything else that is not a plain slot number is dropped instead of kicking the player.
 * The first such packet is written to the log, so the cause can be found.
 */
public final class PacketGuard26_4 {

    private static final Logger LOGGER = Logger.getLogger("BetterViaBedrock");
    private static final String HANDLER = "betterviabedrock-guard-26_4";
    private static final int SET_HELD_SLOT = 108;
    private static final int SET_OBJECTIVE = 109;
    private static volatile boolean reported;

    private PacketGuard26_4() {
    }

    public static void init() {
        ViaProxy.EVENT_MANAGER.registerConsumer((Consumer<Client2ProxyChannelInitializeEvent>) event -> {
            if (event.getType() == ITyped.Type.POST && !event.isLegacyPassthrough() && event.getChannel().pipeline().get("via-codec") != null) {
                event.getChannel().pipeline().addBefore("via-codec", HANDLER, new Guard());
            }
        }, Client2ProxyChannelInitializeEvent.class);
    }

    private static final class Guard extends ChannelOutboundHandlerAdapter {
        @Override
        public void write(final ChannelHandlerContext ctx, final Object msg, final ChannelPromise promise) throws Exception {
            if (!(msg instanceof ByteBuf buf)) {
                ctx.write(msg, promise);
                return;
            }
            final ProxyConnection connection = ProxyConnection.fromChannel(ctx.channel());
            if (connection == null || connection.getC2pConnectionState() != ConnectionState.PLAY
                    || connection.getClientVersion() == null || connection.getClientVersion().getVersion() < Java26_4.PROTOCOL) {
                ctx.write(msg, promise);
                return;
            }
            final int start = buf.readerIndex();
            try {
                if (Types.VAR_INT.readPrimitive(buf) != SET_HELD_SLOT) {
                    buf.readerIndex(start);
                    ctx.write(msg, promise);
                    return;
                }
                final int payload = buf.readerIndex();
                Types.VAR_INT.readPrimitive(buf); // slot
                if (!buf.isReadable()) {
                    buf.readerIndex(start);
                    ctx.write(msg, promise);
                    return;
                }
                buf.readerIndex(payload);
                final boolean objective = looksLikeObjective(buf);
                buf.readerIndex(payload);
                report(connection, buf, objective);
                if (objective) {
                    final ByteBuf out = ctx.alloc().buffer(buf.readableBytes() + 1);
                    Types.VAR_INT.writePrimitive(out, SET_OBJECTIVE);
                    out.writeBytes(buf);
                    buf.release();
                    ctx.write(out, promise);
                } else {
                    buf.release();
                    promise.setSuccess();
                }
            } catch (RuntimeException e) {
                buf.readerIndex(start);
                ctx.write(msg, promise);
            }
        }
    }

    /** set_objective: objective name (string), mode (0 add, 1 remove, 2 update). */
    private static boolean looksLikeObjective(final ByteBuf buf) {
        try {
            final int length = Types.VAR_INT.readPrimitive(buf);
            if (length <= 0 || length > 32767 || buf.readableBytes() < length + 1) {
                return false;
            }
            final byte[] name = new byte[length];
            buf.readBytes(name);
            final String text = new String(name, StandardCharsets.UTF_8);
            if (text.chars().anyMatch(c -> c < 0x20 || c == 0xFFFD)) {
                return false;
            }
            final byte mode = buf.readByte();
            return mode >= 0 && mode <= 2;
        } catch (RuntimeException e) {
            return false;
        }
    }

    private static void report(final ProxyConnection connection, final ByteBuf payload, final boolean objective) {
        if (reported) {
            return;
        }
        reported = true;
        String pipeline = "?";
        try {
            final UserConnection user = connection.getUserConnection();
            pipeline = user.getProtocolInfo().getPipeline().pipes().stream().map(p -> p.getClass().getSimpleName()).toList().toString();
        } catch (Throwable ignored) {
        }
        LOGGER.warning("[BetterViaBedrock] Fixed a broken set_held_slot for Java " + connection.getClientVersion().getName()
                + " (" + (objective ? "scoreboard objective with 26.3 id, sent as set_objective" : "unknown content, dropped") + "). "
                + "Please send this line to BetterPMMP: pipeline=" + pipeline + " data="
                + ByteBufUtil.hexDump(payload, payload.readerIndex(), Math.min(96, payload.readableBytes())));
    }
}
