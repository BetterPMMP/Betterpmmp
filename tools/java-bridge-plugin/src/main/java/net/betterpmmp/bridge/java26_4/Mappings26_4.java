/*
 * BetterViaBedrock - BetterPMMP's Java bridge, a plugin for ViaProxy.
 * GPL-3.0-or-later. Powered by ViaProxy, ViaVersion and ViaBedrock (GPL-3.0); their licences and credits apply.
 */
package net.betterpmmp.bridge.java26_4;

import com.google.gson.JsonArray;
import com.google.gson.JsonObject;
import com.google.gson.JsonParser;

import java.io.InputStream;
import java.io.InputStreamReader;
import java.nio.charset.StandardCharsets;
import java.util.Arrays;
import java.util.HashMap;
import java.util.Map;

/**
 * Id tables from Java 26.3 to 26.4, generated from the data reports of both official servers
 * (resources/betterpmmp/java26_4.json): registry ids by name, block states by block and properties.
 */
public final class Mappings26_4 {

    private static Mappings26_4 instance;

    private final int[] blockStates;
    private final Map<String, int[]> forward = new HashMap<>();
    private final Map<String, int[]> backward = new HashMap<>();
    private final Map<String, String[]> names = new HashMap<>();
    private final String[] newComponentNames;

    private Mappings26_4(final JsonObject json) {
        this.blockStates = ints(json.getAsJsonArray("blockstates"));
        final JsonObject maps = json.getAsJsonObject("maps");
        for (final String key : maps.keySet()) {
            final int[] map = ints(maps.getAsJsonArray(key));
            this.forward.put(key, map);
            int max = -1;
            for (final int id : map) {
                max = Math.max(max, id);
            }
            final int[] back = new int[max + 1];
            Arrays.fill(back, -1);
            for (int i = map.length - 1; i >= 0; i--) {
                if (map[i] >= 0) {
                    back[map[i]] = i;
                }
            }
            this.backward.put(key, back);
        }
        final JsonObject oldNames = json.getAsJsonObject("names26_3");
        for (final String key : oldNames.keySet()) {
            this.names.put(key, strings(oldNames.getAsJsonArray(key)));
        }
        this.newComponentNames = strings(json.getAsJsonObject("names26_4").getAsJsonArray("data_component_type"));
    }

    public static synchronized Mappings26_4 get() {
        if (instance == null) {
            try (InputStream in = Mappings26_4.class.getClassLoader().getResourceAsStream("betterpmmp/java26_4.json")) {
                if (in == null) {
                    throw new IllegalStateException("betterpmmp/java26_4.json missing in BetterViaBedrock.jar");
                }
                instance = new Mappings26_4(JsonParser.parseReader(new InputStreamReader(in, StandardCharsets.UTF_8)).getAsJsonObject());
            } catch (java.io.IOException e) {
                throw new IllegalStateException(e);
            }
        }
        return instance;
    }

    private static int[] ints(final JsonArray array) {
        final int[] out = new int[array.size()];
        for (int i = 0; i < out.length; i++) {
            out[i] = array.get(i).getAsInt();
        }
        return out;
    }

    private static String[] strings(final JsonArray array) {
        final String[] out = new String[array.size()];
        for (int i = 0; i < out.length; i++) {
            out[i] = array.get(i).getAsString();
        }
        return out;
    }

    /** 26.3 block state id to 26.4 (unknown ids stay as they are). */
    public int blockState(final int id) {
        return id >= 0 && id < this.blockStates.length ? this.blockStates[id] : id;
    }

    /** 26.3 id to 26.4 id in a registry ("item", "block", "entity_type", "sound_event", ...); -1 when removed. */
    public int map(final String registry, final int id) {
        final int[] map = this.forward.get(registry);
        if (map == null || id < 0 || id >= map.length) {
            return id;
        }
        return map[id];
    }

    /** 26.4 id back to 26.3; -1 for entries 26.3 does not have. */
    public int unmap(final String registry, final int id) {
        final int[] map = this.backward.get(registry);
        if (map == null || id < 0 || id >= map.length) {
            return id;
        }
        return map[id];
    }

    /** Name of a 26.3 id ("particle_type", "entity_type", "data_component_type", "sound_event"). */
    public String name(final String registry, final int id) {
        final String[] list = this.names.get(registry);
        return list != null && id >= 0 && id < list.length ? list[id] : null;
    }

    public String newComponentName(final int id) {
        return id >= 0 && id < this.newComponentNames.length ? this.newComponentNames[id] : null;
    }
}
