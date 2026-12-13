/*
 * BetterViaBedrock - BetterPMMP's Java bridge, a plugin for ViaProxy.
 * GPL-3.0-or-later. Powered by ViaProxy, ViaVersion and ViaBedrock (GPL-3.0); their licences and credits apply.
 */
package net.betterpmmp.bridge.java26_4;

import com.viaversion.viaversion.api.protocol.packet.State;

/** Java 26.4 (protocol 778) clientbound configuration packets, in id order. */
public enum ClientboundConfigurationPackets26_4 implements ClientboundPacket26_4 {

    COOKIE_REQUEST,
    CUSTOM_PAYLOAD,
    DISCONNECT,
    FINISH_CONFIGURATION,
    KEEP_ALIVE,
    PING,
    RESET_CHAT,
    REGISTRY_DATA,
    RESOURCE_PACK_POP,
    RESOURCE_PACK_PUSH,
    POST_EFFECTS,
    STORE_COOKIE,
    TRANSFER,
    UPDATE_ENABLED_FEATURES,
    UPDATE_TAGS,
    SELECT_KNOWN_PACKS,
    CUSTOM_REPORT_DETAILS,
    SERVER_LINKS,
    CLEAR_DIALOG,
    SHOW_DIALOG,
    CODE_OF_CONDUCT,
    COMMANDS;

    @Override
    public int getId() {
        return ordinal();
    }

    @Override
    public String getName() {
        return name();
    }

    @Override
    public State state() {
        return State.CONFIGURATION;
    }
}
