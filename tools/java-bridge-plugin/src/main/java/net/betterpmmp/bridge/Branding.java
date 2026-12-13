/*
 * BetterViaBedrock - BetterPMMP's Java bridge, a plugin for ViaProxy.
 * GPL-3.0-or-later. Powered by ViaProxy, ViaVersion and ViaBedrock (GPL-3.0); their licences and credits apply.
 */
package net.betterpmmp.bridge;

import com.viaversion.viaversion.api.connection.StorableObject;
import com.viaversion.viaversion.api.connection.UserConnection;
import com.viaversion.viaversion.api.protocol.packet.PacketWrapper;
import com.viaversion.viaversion.api.protocol.packet.State;
import com.viaversion.viaversion.api.type.Types;
import com.viaversion.viaversion.protocols.v26_2to26_3.packet.ClientboundPackets26_3;
import io.netty.buffer.ByteBuf;
import io.netty.buffer.Unpooled;
import io.netty.channel.ChannelFutureListener;
import net.raphimc.netminecraft.packet.Packet;
import net.raphimc.netminecraft.packet.PacketTypes;
import net.raphimc.netminecraft.packet.impl.common.S2CCustomPayloadPacket;
import net.raphimc.viabedrock.api.util.TextUtil;
import net.raphimc.viabedrock.protocol.BedrockProtocol;
import net.raphimc.viabedrock.protocol.ClientboundBedrockPackets;
import net.raphimc.viaproxy.ViaProxy;
import net.raphimc.viaproxy.plugins.events.ConnectEvent;
import net.raphimc.viaproxy.proxy.packethandler.PacketHandler;
import net.raphimc.viaproxy.proxy.session.ProxyConnection;

import java.util.List;
import java.util.function.Consumer;

/**
 * BetterViaBedrock branding for Java players: the server brand (F3, crash reports) names BetterViaBedrock with
 * ViaProxy, and the tab list footer shows BetterViaBedrock and the BetterPMMP GitHub (betterpmmp.yml:
 * java-bridge.tab-branding).
 */
final class Branding {

    static final String NAME = "BetterViaBedrock";
    private static final String GITHUB = "github.com/BetterPMMP/Betterpmmp";

    private Branding() {
    }

    static void init() {
        ViaProxy.EVENT_MANAGER.registerConsumer((Consumer<ConnectEvent>) event -> event.getProxyConnection().getPacketHandlers().add(new BrandHandler(event.getProxyConnection())), ConnectEvent.class);
    }

    /** Sends the tab list footer once the Java player is in the game (Bedrock "player spawn" status). */
    static void installTabList(final BedrockProtocol protocol) {
        if (!Boolean.parseBoolean(System.getProperty("betterviabedrock.tabList", "true"))) {
            return;
        }
        protocol.appendClientbound(ClientboundBedrockPackets.PLAY_STATUS, wrapper -> {
            final UserConnection user = wrapper.user();
            if (user.has(TabListSent.class) || user.getProtocolInfo().getClientState() != State.PLAY) {
                return;
            }
            user.put(new TabListSent());
            final PacketWrapper tabList = PacketWrapper.create(ClientboundPackets26_3.TAB_LIST, user);
            tabList.write(Types.TAG, TextUtil.stringToNbt("")); // header: left to the server
            tabList.write(Types.TAG, TextUtil.stringToNbt("§7Java via §b" + NAME + " §8· §7" + GITHUB));
            tabList.scheduleSend(BedrockProtocol.class);
        });
    }

    private static final class TabListSent implements StorableObject {
    }

    /** Runs after ViaProxy's own brand handler and puts BetterViaBedrock in front ("BetterViaBedrock/ViaProxy (...) -> ..."). */
    private static final class BrandHandler extends PacketHandler {

        BrandHandler(final ProxyConnection proxyConnection) {
            super(proxyConnection);
        }

        @Override
        public boolean handleP2S(final Packet packet, final List<ChannelFutureListener> listeners) {
            if (packet instanceof S2CCustomPayloadPacket payload && payload.channel != null
                && (payload.channel.equals("minecraft:brand") || payload.channel.equals("brand") || payload.channel.equals("MC|Brand"))) {
                try {
                    final String brand = PacketTypes.readString(Unpooled.wrappedBuffer(payload.data), Short.MAX_VALUE);
                    if (brand.startsWith("ViaProxy")) {
                        final ByteBuf out = Unpooled.buffer();
                        PacketTypes.writeString(out, NAME + "/" + brand);
                        payload.data = new byte[out.readableBytes()];
                        out.readBytes(payload.data);
                        out.release();
                    }
                } catch (RuntimeException ignored) {
                }
            }
            return true;
        }
    }
}
