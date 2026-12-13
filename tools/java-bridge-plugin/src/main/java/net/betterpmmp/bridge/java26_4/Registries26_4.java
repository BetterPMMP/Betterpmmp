/*
 * BetterViaBedrock - BetterPMMP's Java bridge, a plugin for ViaProxy.
 * GPL-3.0-or-later. Powered by ViaProxy, ViaVersion and ViaBedrock (GPL-3.0); their licences and credits apply.
 */
package net.betterpmmp.bridge.java26_4;

import com.google.gson.JsonArray;
import com.google.gson.JsonElement;
import com.google.gson.JsonObject;
import com.google.gson.JsonParser;
import com.google.gson.JsonPrimitive;
import com.viaversion.nbt.tag.ByteTag;
import com.viaversion.nbt.tag.CompoundTag;
import com.viaversion.nbt.tag.FloatTag;
import com.viaversion.nbt.tag.IntTag;
import com.viaversion.nbt.tag.ListTag;
import com.viaversion.nbt.tag.LongTag;
import com.viaversion.nbt.tag.StringTag;
import com.viaversion.nbt.tag.Tag;
import com.viaversion.viaversion.api.minecraft.RegistryEntry;

import java.io.InputStream;
import java.io.InputStreamReader;
import java.nio.charset.StandardCharsets;
import java.util.LinkedHashMap;
import java.util.Map;

/**
 * Registry content the 26.4 client needs that a 26.3 server does not send: the new registries "block_sound_set"
 * and "dispense_behavior", the 26.4 block transformers, and the new jukebox song.
 * The entries are the vanilla 26.4 data (resources/betterpmmp/java26_4_registries.json), sent with their data.
 */
final class Registries26_4 {

    private static Map<String, RegistryEntry[]> registries;

    private Registries26_4() {
    }

    static synchronized Map<String, RegistryEntry[]> get() {
        if (registries == null) {
            final Map<String, RegistryEntry[]> result = new LinkedHashMap<>();
            try (InputStream in = Registries26_4.class.getClassLoader().getResourceAsStream("betterpmmp/java26_4_registries.json")) {
                if (in == null) {
                    throw new IllegalStateException("betterpmmp/java26_4_registries.json missing in BetterViaBedrock.jar");
                }
                final JsonObject json = JsonParser.parseReader(new InputStreamReader(in, StandardCharsets.UTF_8)).getAsJsonObject();
                for (final String registry : json.keySet()) {
                    final JsonObject entries = json.getAsJsonObject(registry);
                    final RegistryEntry[] list = new RegistryEntry[entries.size()];
                    int i = 0;
                    for (final String key : entries.keySet()) {
                        list[i++] = new RegistryEntry(key, toTag(entries.get(key)));
                    }
                    result.put(registry, list);
                }
            } catch (java.io.IOException e) {
                throw new IllegalStateException(e);
            }
            registries = result;
        }
        return registries;
    }

    /** Registries whose 26.4 vanilla content replaces what the server sends (the format changed). */
    private static final java.util.Set<String> REPLACE = java.util.Set.of("minecraft:block_transformer");

    /** The server's entries plus the 26.4 entries it lacks (or the 26.4 entries for replaced registries). */
    static RegistryEntry[] combine(final String registry, final RegistryEntry[] theirs, final RegistryEntry[] ours) {
        final String key = registry.contains(":") ? registry : "minecraft:" + registry;
        if (REPLACE.contains(key) || theirs == null) {
            return ours;
        }
        final java.util.List<RegistryEntry> result = new java.util.ArrayList<>(java.util.Arrays.asList(theirs));
        final java.util.Set<String> present = new java.util.HashSet<>();
        for (final RegistryEntry entry : theirs) {
            present.add(entry.key().contains(":") ? entry.key() : "minecraft:" + entry.key());
        }
        for (final RegistryEntry entry : ours) {
            if (!present.contains(entry.key())) {
                result.add(entry);
            }
        }
        return result.toArray(new RegistryEntry[0]);
    }

    @SuppressWarnings({"unchecked", "rawtypes"})
    private static Tag toTag(final JsonElement element) {
        if (element.isJsonObject()) {
            final CompoundTag tag = new CompoundTag();
            for (final Map.Entry<String, JsonElement> entry : element.getAsJsonObject().entrySet()) {
                tag.put(entry.getKey(), toTag(entry.getValue()));
            }
            return tag;
        }
        if (element.isJsonArray()) {
            final JsonArray array = element.getAsJsonArray();
            final ListTag list = new ListTag();
            for (final JsonElement item : array) {
                list.add(toTag(item));
            }
            return list;
        }
        final JsonPrimitive primitive = element.getAsJsonPrimitive();
        if (primitive.isBoolean()) {
            return new ByteTag((byte) (primitive.getAsBoolean() ? 1 : 0));
        }
        if (primitive.isNumber()) {
            final String text = primitive.getAsString();
            if (text.contains(".") || text.contains("e") || text.contains("E")) {
                return new FloatTag(primitive.getAsFloat());
            }
            final long value = primitive.getAsLong();
            return value == (int) value ? new IntTag((int) value) : new LongTag(value);
        }
        return new StringTag(primitive.getAsString());
    }
}
