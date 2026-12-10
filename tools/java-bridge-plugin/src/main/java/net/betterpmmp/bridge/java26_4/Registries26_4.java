/*
 * BetterPMMP-Bridge - ViaProxy plugin for BetterPMMP's Java bridge.
 * GPL-3.0-or-later (extends ViaProxy/ViaBedrock, which are GPL-3.0).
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
 * Registries the 26.4 client needs from the server that 26.3 did not have ("block_sound_set",
 * "dispense_behavior"; item prototypes refer to them, e.g. dispense_behavior "minecraft:default").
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
                    throw new IllegalStateException("betterpmmp/java26_4_registries.json missing in BetterPMMP-Bridge.jar");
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
