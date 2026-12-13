/*
 * BetterViaBedrock - BetterPMMP's Java bridge, a plugin for ViaProxy.
 * GPL-3.0-or-later. Powered by ViaProxy, ViaVersion and ViaBedrock (GPL-3.0); their licences and credits apply.
 */
package net.betterpmmp.bridge.java26_4;

import com.viaversion.viaversion.api.minecraft.data.StructuredData;
import com.viaversion.viaversion.api.minecraft.data.StructuredDataKey;
import com.viaversion.viaversion.api.minecraft.item.Item;
import com.viaversion.viaversion.api.minecraft.item.StructuredItem;
import com.viaversion.viaversion.api.type.Type;
import com.viaversion.viaversion.api.type.Types;
import com.viaversion.viaversion.api.type.types.version.VersionedTypes;
import io.netty.buffer.ByteBuf;
import io.netty.buffer.Unpooled;

import java.util.HashMap;
import java.util.Map;

/**
 * Items between Java 26.3 and 26.4: item ids and data component ids moved (new blocks and items, the new
 * "dispense_behavior" component), and three components changed their format:
 * <ul>
 *     <li>tooltip_display: a new "split lines" flag in front,</li>
 *     <li>consumable: the sound became optional,</li>
 *     <li>equippable: the equip sound and the shearing sound became optional.</li>
 * </ul>
 * Sound ids inside those components are remapped too.
 */
public final class Items26_4 {

    private Items26_4() {
    }

    /** Reads a 26.3 item and writes it as 26.4. */
    public static final Type<Item> ITEM = new Type<>("Item26_4", Item.class) {
        @Override
        public Item read(final ByteBuf buffer) {
            return VersionedTypes.V26_3.item.read(buffer);
        }

        @Override
        public void write(final ByteBuf buffer, final Item item) {
            writeItem(buffer, item, false);
        }
    };

    /** Reads a 26.4 item with length prefixed components (creative inventory) and returns it as 26.3. */
    public static final Type<Item> LENGTH_PREFIXED_ITEM_FROM_CLIENT = new Type<>("LengthPrefixedItem26_4", Item.class) {
        @Override
        public Item read(final ByteBuf buffer) {
            final int amount = Types.VAR_INT.readPrimitive(buffer);
            if (amount <= 0) {
                return StructuredItem.empty();
            }
            final Mappings26_4 m = Mappings26_4.get();
            final int itemId = Math.max(0, m.unmap("item", Types.VAR_INT.readPrimitive(buffer)));
            final int added = Types.VAR_INT.readPrimitive(buffer);
            final int removed = Types.VAR_INT.readPrimitive(buffer);
            final Map<StructuredDataKey<?>, StructuredData<?>> data = new HashMap<>();
            for (int i = 0; i < added; i++) {
                final int newId = Types.VAR_INT.readPrimitive(buffer);
                final int length = Types.VAR_INT.readPrimitive(buffer);
                final byte[] payload = new byte[length];
                buffer.readBytes(payload);
                final int oldId = m.unmap("data_component_type", newId);
                final StructuredDataKey<?> key = oldId < 0 ? null : VersionedTypes.V26_3.structuredData.key(oldId);
                if (key == null) {
                    continue; // a 26.4-only component (dispense_behavior)
                }
                final ByteBuf converted = Unpooled.wrappedBuffer(fromClientComponent(m.name("data_component_type", oldId), payload));
                try {
                    data.put(key, readData(key, converted, oldId));
                } finally {
                    converted.release();
                }
            }
            for (int i = 0; i < removed; i++) {
                final int oldId = m.unmap("data_component_type", Types.VAR_INT.readPrimitive(buffer));
                final StructuredDataKey<?> key = oldId < 0 ? null : VersionedTypes.V26_3.structuredData.key(oldId);
                if (key != null) {
                    data.put(key, StructuredData.empty(key, oldId));
                }
            }
            return new StructuredItem(itemId, amount, new com.viaversion.viaversion.api.minecraft.data.StructuredDataContainer(data));
        }

        @Override
        public void write(final ByteBuf buffer, final Item item) {
            VersionedTypes.V26_3.lengthPrefixedItem.write(buffer, item);
        }
    };

    private static <T> StructuredData<T> readData(final StructuredDataKey<T> key, final ByteBuf buffer, final int id) {
        return StructuredData.of(key, key.type().read(buffer), id);
    }

    public static void writeItem(final ByteBuf buffer, final Item item, final boolean lengthPrefixed) {
        if (item == null || item.isEmpty()) {
            Types.VAR_INT.writePrimitive(buffer, 0);
            return;
        }
        final Mappings26_4 m = Mappings26_4.get();
        Types.VAR_INT.writePrimitive(buffer, item.amount());
        final int newItem = m.map("item", item.identifier());
        Types.VAR_INT.writePrimitive(buffer, newItem < 0 ? 0 : newItem);

        final Map<StructuredDataKey<?>, StructuredData<?>> data = item.dataContainer().data();
        int values = 0;
        int markers = 0;
        for (final StructuredData<?> value : data.values()) {
            if (m.map("data_component_type", value.id()) < 0) {
                continue;
            }
            if (value.isPresent()) {
                values++;
            } else {
                markers++;
            }
        }
        Types.VAR_INT.writePrimitive(buffer, values);
        Types.VAR_INT.writePrimitive(buffer, markers);
        for (final StructuredData<?> value : data.values()) {
            final int newId = m.map("data_component_type", value.id());
            if (newId < 0 || !value.isPresent()) {
                continue;
            }
            Types.VAR_INT.writePrimitive(buffer, newId);
            final ByteBuf raw = Unpooled.buffer();
            try {
                value.write(raw);
                final byte[] bytes = new byte[raw.readableBytes()];
                raw.readBytes(bytes);
                final byte[] converted = toClientComponent(m.name("data_component_type", value.id()), bytes);
                if (lengthPrefixed) {
                    Types.VAR_INT.writePrimitive(buffer, converted.length);
                }
                buffer.writeBytes(converted);
            } finally {
                raw.release();
            }
        }
        for (final StructuredData<?> value : data.values()) {
            final int newId = m.map("data_component_type", value.id());
            if (newId >= 0 && value.isEmpty()) {
                Types.VAR_INT.writePrimitive(buffer, newId);
            }
        }
    }

    /** A 26.3 component value as 26.4 bytes. */
    static byte[] toClientComponent(final String name, final byte[] bytes) {
        if (name == null) {
            return bytes;
        }
        final ByteBuf in = Unpooled.wrappedBuffer(bytes);
        final ByteBuf out = Unpooled.buffer(bytes.length + 4);
        try {
            switch (name) {
                case "minecraft:tooltip_display" -> {
                    out.writeBoolean(false); // split lines
                    out.writeBytes(in);
                }
                case "minecraft:consumable" -> {
                    out.writeFloat(in.readFloat()); // consume seconds
                    Types.VAR_INT.writePrimitive(out, Types.VAR_INT.readPrimitive(in)); // animation
                    out.writeBoolean(true); // the sound is optional now
                    copySoundHolder(in, out, true);
                    out.writeBytes(in); // particles, effects
                }
                case "minecraft:equippable" -> {
                    Types.VAR_INT.writePrimitive(out, Types.VAR_INT.readPrimitive(in)); // slot
                    out.writeBoolean(true); // equip sound is optional now
                    copySoundHolder(in, out, true);
                    copyOptionalString(in, out); // asset id
                    copyOptionalString(in, out); // camera overlay
                    copyOptionalHolderSet(in, out, true); // allowed entities
                    out.writeBytes(in, 5); // dispensable, swappable, damage on hurt, equip on interact, can be sheared
                    out.writeBoolean(true); // shearing sound is optional now
                    copySoundHolder(in, out, true);
                    out.writeBytes(in);
                }
                default -> {
                    return bytes;
                }
            }
            final byte[] result = new byte[out.readableBytes()];
            out.readBytes(result);
            return result;
        } catch (RuntimeException e) {
            return bytes;
        } finally {
            in.release();
            out.release();
        }
    }

    /** A 26.4 component value from the client as 26.3 bytes. */
    static byte[] fromClientComponent(final String name, final byte[] bytes) {
        if (name == null) {
            return bytes;
        }
        final ByteBuf in = Unpooled.wrappedBuffer(bytes);
        final ByteBuf out = Unpooled.buffer(bytes.length + 4);
        try {
            switch (name) {
                case "minecraft:tooltip_display" -> {
                    in.readBoolean(); // split lines
                    out.writeBytes(in);
                }
                case "minecraft:consumable" -> {
                    out.writeFloat(in.readFloat());
                    Types.VAR_INT.writePrimitive(out, Types.VAR_INT.readPrimitive(in));
                    if (in.readBoolean()) {
                        copySoundHolder(in, out, false);
                    } else {
                        writeSoundByName(out, "minecraft:entity.generic.eat");
                    }
                    out.writeBytes(in);
                }
                case "minecraft:equippable" -> {
                    Types.VAR_INT.writePrimitive(out, Types.VAR_INT.readPrimitive(in));
                    if (in.readBoolean()) {
                        copySoundHolder(in, out, false);
                    } else {
                        writeSoundByName(out, "minecraft:item.armor.equip_generic");
                    }
                    copyOptionalString(in, out);
                    copyOptionalString(in, out);
                    copyOptionalHolderSet(in, out, false);
                    out.writeBytes(in, 5);
                    if (in.readBoolean()) {
                        copySoundHolder(in, out, false);
                    } else {
                        writeSoundByName(out, "minecraft:item.shears.snip");
                    }
                    out.writeBytes(in);
                }
                default -> {
                    return bytes;
                }
            }
            final byte[] result = new byte[out.readableBytes()];
            out.readBytes(result);
            return result;
        } catch (RuntimeException e) {
            return bytes;
        } finally {
            in.release();
            out.release();
        }
    }

    /** Holder&lt;SoundEvent&gt;: registry id + 1, or 0 followed by an inline sound (identifier, optional range). */
    static void copySoundHolder(final ByteBuf in, final ByteBuf out, final boolean toClient) {
        final int holder = Types.VAR_INT.readPrimitive(in);
        if (holder == 0) {
            Types.VAR_INT.writePrimitive(out, 0);
            Types.STRING.write(out, Types.STRING.read(in));
            final boolean hasRange = in.readBoolean();
            out.writeBoolean(hasRange);
            if (hasRange) {
                out.writeFloat(in.readFloat());
            }
            return;
        }
        final Mappings26_4 m = Mappings26_4.get();
        final int id = toClient ? m.map("sound_event", holder - 1) : m.unmap("sound_event", holder - 1);
        Types.VAR_INT.writePrimitive(out, Math.max(0, id) + 1);
    }

    private static void writeSoundByName(final ByteBuf out, final String name) {
        Types.VAR_INT.writePrimitive(out, 0);
        Types.STRING.write(out, name);
        out.writeBoolean(false);
    }

    private static void copyOptionalString(final ByteBuf in, final ByteBuf out) {
        final boolean present = in.readBoolean();
        out.writeBoolean(present);
        if (present) {
            Types.STRING.write(out, Types.STRING.read(in));
        }
    }

    private static void copyOptionalHolderSet(final ByteBuf in, final ByteBuf out, final boolean toClient) {
        final boolean present = in.readBoolean();
        out.writeBoolean(present);
        if (!present) {
            return;
        }
        final int size = Types.VAR_INT.readPrimitive(in);
        Types.VAR_INT.writePrimitive(out, size);
        if (size == 0) {
            Types.STRING.write(out, Types.STRING.read(in)); // tag
            return;
        }
        final Mappings26_4 m = Mappings26_4.get();
        for (int i = 0; i < size - 1; i++) {
            final int id = Types.VAR_INT.readPrimitive(in);
            Types.VAR_INT.writePrimitive(out, Math.max(0, toClient ? m.map("entity_type", id) : m.unmap("entity_type", id)));
        }
    }
}
