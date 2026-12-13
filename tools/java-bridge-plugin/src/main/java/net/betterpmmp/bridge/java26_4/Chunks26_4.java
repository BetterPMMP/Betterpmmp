/*
 * BetterViaBedrock - BetterPMMP's Java bridge, a plugin for ViaProxy.
 * GPL-3.0-or-later. Powered by ViaProxy, ViaVersion and ViaBedrock (GPL-3.0); their licences and credits apply.
 */
package net.betterpmmp.bridge.java26_4;

import com.viaversion.viaversion.api.type.Types;
import io.netty.buffer.ByteBuf;
import io.netty.buffer.Unpooled;

/**
 * Chunk sections with 26.4 block state ids. Section layout (unchanged since 1.21.5): block count (short),
 * fluid count (short), block states and biomes as paletted containers: bits per entry (byte), the palette
 * (one id, a list of ids, or nothing for the global palette) and the packed longs without a length.
 * Block state ids change. Biomes changed resolution in 26.4: one entry per block (16x16x16) instead of
 * one per 4x4x4 cell, with the block-state palette limits (1-4 bits linear, 5-8 bits hash map).
 */
final class Chunks26_4 {

    private static final int BLOCKS = 4096;
    private static final int BIOMES = 64;

    private Chunks26_4() {
    }

    static byte[] rewriteSections(final byte[] data) {
        final ByteBuf in = Unpooled.wrappedBuffer(data);
        final ByteBuf out = Unpooled.buffer(data.length + 64);
        try {
            while (in.isReadable()) {
                out.writeShort(in.readShort()); // block count
                out.writeShort(in.readShort()); // fluid count
                container(in, out, BLOCKS, true);
                biomes(in, out);
            }
            final byte[] result = new byte[out.readableBytes()];
            out.readBytes(result);
            return result;
        } catch (RuntimeException e) {
            return data; // unknown layout: better an odd chunk than a disconnect
        } finally {
            in.release();
            out.release();
        }
    }

    private static void container(final ByteBuf in, final ByteBuf out, final int entries, final boolean blocks) {
        final int bits = in.readUnsignedByte();
        out.writeByte(bits);
        final Mappings26_4 m = Mappings26_4.get();
        if (bits == 0) {
            final int id = Types.VAR_INT.readPrimitive(in);
            Types.VAR_INT.writePrimitive(out, blocks ? m.blockState(id) : id);
            return;
        }
        final boolean global = blocks ? bits > 8 : bits > 3;
        if (!global) {
            final int size = Types.VAR_INT.readPrimitive(in);
            Types.VAR_INT.writePrimitive(out, size);
            for (int i = 0; i < size; i++) {
                final int id = Types.VAR_INT.readPrimitive(in);
                Types.VAR_INT.writePrimitive(out, blocks ? m.blockState(id) : id);
            }
        }
        final int perLong = 64 / bits;
        final int longs = (entries + perLong - 1) / perLong;
        if (!global || !blocks) {
            out.writeBytes(in, longs * 8);
            return;
        }
        // global palette: every entry is a block state id
        final long mask = (1L << bits) - 1;
        for (int l = 0; l < longs; l++) {
            final long value = in.readLong();
            long result = 0;
            for (int j = 0; j < perLong; j++) {
                final int shift = j * bits;
                final int id = (int) ((value >>> shift) & mask);
                result |= ((long) m.blockState(id) & mask) << shift;
            }
            out.writeLong(result);
        }
    }

    /** 26.3 biomes (4x4x4, 1-3 bits indirect, else global) to 26.4 (16x16x16, palette up to 8 bits). */
    private static void biomes(final ByteBuf in, final ByteBuf out) {
        final int bits = in.readUnsignedByte();
        if (bits == 0) {
            out.writeByte(0);
            Types.VAR_INT.writePrimitive(out, Types.VAR_INT.readPrimitive(in));
            return;
        }
        int[] palette = null;
        if (bits <= 3) {
            palette = new int[Types.VAR_INT.readPrimitive(in)];
            for (int i = 0; i < palette.length; i++) {
                palette[i] = Types.VAR_INT.readPrimitive(in);
            }
        }
        final int[] values = unpack(in, bits, BIOMES); // palette indices, or biome ids for the global palette
        if (palette == null) {
            // global palette: build a palette from the ids used
            final java.util.LinkedHashMap<Integer, Integer> index = new java.util.LinkedHashMap<>();
            for (int i = 0; i < values.length; i++) {
                final int id = values[i];
                Integer at = index.get(id);
                if (at == null) {
                    at = index.size();
                    index.put(id, at);
                }
                values[i] = at;
            }
            palette = index.keySet().stream().mapToInt(Integer::intValue).toArray();
        }
        if (palette.length == 1) {
            out.writeByte(0);
            Types.VAR_INT.writePrimitive(out, palette[0]);
            return;
        }
        final int outBits = Math.max(1, 32 - Integer.numberOfLeadingZeros(palette.length - 1));
        out.writeByte(outBits);
        Types.VAR_INT.writePrimitive(out, palette.length);
        for (final int id : palette) {
            Types.VAR_INT.writePrimitive(out, id);
        }
        final int[] full = new int[BLOCKS];
        for (int i = 0; i < BLOCKS; i++) {
            final int x = i & 15;
            final int z = (i >> 4) & 15;
            final int y = i >> 8;
            full[i] = values[((y >> 2) << 4) | ((z >> 2) << 2) | (x >> 2)];
        }
        pack(out, full, outBits);
    }

    private static int[] unpack(final ByteBuf in, final int bits, final int entries) {
        final int perLong = 64 / bits;
        final int longs = (entries + perLong - 1) / perLong;
        final long mask = (1L << bits) - 1;
        final int[] values = new int[entries];
        int n = 0;
        for (int l = 0; l < longs; l++) {
            final long value = in.readLong();
            for (int j = 0; j < perLong && n < entries; j++) {
                values[n++] = (int) ((value >>> (j * bits)) & mask);
            }
        }
        return values;
    }

    private static void pack(final ByteBuf out, final int[] values, final int bits) {
        final int perLong = 64 / bits;
        final long mask = (1L << bits) - 1;
        for (int start = 0; start < values.length; start += perLong) {
            long value = 0;
            for (int j = 0; j < perLong && start + j < values.length; j++) {
                value |= (values[start + j] & mask) << (j * bits);
            }
            out.writeLong(value);
        }
    }
}
