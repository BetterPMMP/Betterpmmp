/*
 * BetterPMMP-Bridge - ViaProxy plugin for BetterPMMP's Java bridge.
 * GPL-3.0-or-later (extends ViaProxy/ViaBedrock, which are GPL-3.0).
 */
package net.betterpmmp.bridge.java26_4;

import com.viaversion.viaversion.api.type.Types;
import io.netty.buffer.ByteBuf;
import io.netty.buffer.Unpooled;

/**
 * Chunk sections with 26.4 block state ids. Section layout (unchanged since 1.21.5): block count (short),
 * fluid count (short), block states and biomes as paletted containers: bits per entry (byte), the palette
 * (one id, a list of ids, or nothing for the global palette) and the packed longs without a length.
 * Only block state ids change; biomes are copied.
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
                container(in, out, BIOMES, false);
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
}
