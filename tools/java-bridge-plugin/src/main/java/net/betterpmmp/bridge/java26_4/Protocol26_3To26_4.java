/*
 * BetterPMMP-Bridge - ViaProxy plugin for BetterPMMP's Java bridge.
 * GPL-3.0-or-later (extends ViaProxy/ViaBedrock, which are GPL-3.0).
 */
package net.betterpmmp.bridge.java26_4;

import com.viaversion.viaversion.api.connection.StorableObject;
import com.viaversion.viaversion.api.connection.UserConnection;
import com.viaversion.viaversion.api.minecraft.Particle;
import com.viaversion.viaversion.api.minecraft.entitydata.EntityData;
import com.viaversion.viaversion.api.minecraft.item.Item;
import com.viaversion.viaversion.api.protocol.AbstractProtocol;
import com.viaversion.viaversion.api.protocol.packet.PacketWrapper;
import com.viaversion.viaversion.api.protocol.packet.provider.PacketTypesProvider;
import com.viaversion.viaversion.api.protocol.packet.provider.SimplePacketTypesProvider;
import com.viaversion.viaversion.api.type.Type;
import com.viaversion.viaversion.api.type.Types;
import com.viaversion.viaversion.api.type.types.version.VersionedTypes;
import com.viaversion.viaversion.protocols.v1_21_7to1_21_9.packet.ServerboundConfigurationPackets1_21_9;
import com.viaversion.viaversion.protocols.v26_2to26_3.packet.ClientboundConfigurationPackets26_3;
import com.viaversion.viaversion.protocols.v26_2to26_3.packet.ClientboundPacket26_3;
import com.viaversion.viaversion.protocols.v26_2to26_3.packet.ClientboundPackets26_3;
import com.viaversion.viaversion.protocols.v26_2to26_3.packet.ServerboundPacket26_3;
import com.viaversion.viaversion.protocols.v26_2to26_3.packet.ServerboundPackets26_3;
import io.netty.buffer.ByteBuf;
import io.netty.buffer.Unpooled;

import java.util.HashMap;
import java.util.List;
import java.util.Map;

import static com.viaversion.viaversion.util.ProtocolUtil.packetTypeMap;

/**
 * Java 26.3 (what ViaBedrock produces) to Java 26.4 (protocol 778), built from the official 26.3 and 26.4
 * servers: packet ids, block states, items, entities, sounds, particles, menus and the changed packets
 * (join game and respawn without seed and debug flag, entity position sync with head rotation, explosions,
 * transfer properties). The new login (key exchange, connection options) is handled by {@link Login26_4}.
 */
public final class Protocol26_3To26_4 extends AbstractProtocol<ClientboundPacket26_3, ClientboundPacket26_4, ServerboundPacket26_3, ServerboundPacket26_3> {

    private static final int LEVEL_EVENT_BLOCK_BREAK = 2001;

    public Protocol26_3To26_4() {
        super(ClientboundPacket26_3.class, ClientboundPacket26_4.class, ServerboundPacket26_3.class, ServerboundPacket26_3.class);
    }

    private static Mappings26_4 m() {
        return Mappings26_4.get();
    }

    @Override
    protected void registerPackets() {
        super.registerPackets();
        Mappings26_4.get(); // load now, not on the first packet

        // --- join game / respawn: the seed and the debug flag are gone
        registerClientbound(ClientboundPackets26_3.LOGIN, wrapper -> {
            final int entityId = wrapper.passthrough(Types.INT);
            wrapper.user().get(Tracker.class).playerId = entityId;
            wrapper.passthrough(Types.BOOLEAN); // hardcore
            wrapper.passthrough(Types.STRING_ARRAY); // dimensions
            wrapper.passthrough(Types.VAR_INT); // max players
            wrapper.passthrough(Types.VAR_INT); // view distance
            wrapper.passthrough(Types.VAR_INT); // simulation distance
            wrapper.passthrough(Types.BOOLEAN); // reduced debug info
            wrapper.passthrough(Types.BOOLEAN); // show death screen
            wrapper.passthrough(Types.BOOLEAN); // limited crafting
            spawnInfo(wrapper);
        });
        registerClientbound(ClientboundPackets26_3.RESPAWN, Protocol26_3To26_4::spawnInfo);

        // --- entities
        registerClientbound(ClientboundPackets26_3.ADD_ENTITY, wrapper -> {
            final int entityId = wrapper.passthrough(Types.VAR_INT);
            wrapper.passthrough(Types.UUID);
            final int type = wrapper.read(Types.VAR_INT);
            wrapper.user().get(Tracker.class).types.put(entityId, type);
            wrapper.write(Types.VAR_INT, Math.max(0, m().map("entity_type", type)));
            wrapper.passthrough(Types.DOUBLE);
            wrapper.passthrough(Types.DOUBLE);
            wrapper.passthrough(Types.DOUBLE);
            wrapper.passthrough(Types.LOW_PRECISION_VECTOR);
            wrapper.passthrough(Types.BYTE);
            wrapper.passthrough(Types.BYTE);
            wrapper.passthrough(Types.BYTE);
            final int data = wrapper.read(Types.VAR_INT);
            wrapper.write(Types.VAR_INT, "minecraft:falling_block".equals(m().name("entity_type", type)) ? m().blockState(data) : data);
        });
        registerClientbound(ClientboundPackets26_3.REMOVE_ENTITIES, wrapper -> {
            final int[] ids = wrapper.passthrough(Types.VAR_INT_ARRAY_PRIMITIVE);
            final Tracker tracker = wrapper.user().get(Tracker.class);
            for (final int id : ids) {
                tracker.types.remove(id);
            }
        });
        registerClientbound(ClientboundPackets26_3.SET_ENTITY_DATA, wrapper -> {
            final int entityId = wrapper.passthrough(Types.VAR_INT);
            final List<EntityData> list = wrapper.read(VersionedTypes.V26_3.entityDataList);
            final Integer type = wrapper.user().get(Tracker.class).types.get(entityId);
            final boolean zombieVillager = type != null && "minecraft:zombie_villager".equals(m().name("entity_type", type));
            final ByteBuf out = Unpooled.buffer();
            try {
                for (final EntityData data : list) {
                    int index = data.id();
                    if (zombieVillager && index >= 19) {
                        index++; // 26.4 added "converting to frostbite" to every zombie (index 19)
                    }
                    out.writeByte(index);
                    Types.VAR_INT.writePrimitive(out, data.dataType().typeId());
                    writeEntityDataValue(out, data);
                }
                out.writeByte(0xFF);
                final byte[] bytes = new byte[out.readableBytes()];
                out.readBytes(bytes);
                wrapper.write(Types.REMAINING_BYTES, bytes);
            } finally {
                out.release();
            }
        });
        registerClientbound(ClientboundPackets26_3.SET_EQUIPMENT, wrapper -> {
            wrapper.passthrough(Types.VAR_INT);
            byte slot;
            do {
                slot = wrapper.passthrough(Types.BYTE);
                wrapper.write(Items26_4.ITEM, wrapper.read(Items26_4.ITEM));
            } while ((slot & 0x80) != 0);
        });
        registerClientbound(ClientboundPackets26_3.ENTITY_POSITION_SYNC, wrapper -> {
            wrapper.passthrough(Types.VAR_INT);
            final int pathType = wrapper.passthrough(Types.VAR_INT);
            if (pathType == 0) { // linear: end position
                wrapper.passthrough(Types.DOUBLE);
                wrapper.passthrough(Types.DOUBLE);
                wrapper.passthrough(Types.DOUBLE);
            } else {
                final int steps = wrapper.passthrough(Types.VAR_INT);
                for (int i = 0; i < steps; i++) {
                    wrapper.passthrough(Types.DOUBLE);
                    wrapper.passthrough(Types.DOUBLE);
                    wrapper.passthrough(Types.DOUBLE);
                    wrapper.passthrough(Types.VAR_INT);
                }
                wrapper.write(Types.BOOLEAN, false); // start immediately
            }
            final float yRot = wrapper.passthrough(Types.FLOAT);
            wrapper.passthrough(Types.FLOAT); // x rot
            wrapper.write(Types.FLOAT, yRot); // head rotation (new)
            wrapper.passthrough(Types.BOOLEAN);
        });

        // --- blocks
        registerClientbound(ClientboundPackets26_3.BLOCK_UPDATE, wrapper -> {
            wrapper.passthrough(Types.BLOCK_POSITION1_14);
            wrapper.write(Types.VAR_INT, m().blockState(wrapper.read(Types.VAR_INT)));
        });
        registerClientbound(ClientboundPackets26_3.SECTION_BLOCKS_UPDATE, wrapper -> {
            wrapper.passthrough(Types.LONG);
            final int count = wrapper.passthrough(Types.VAR_INT);
            for (int i = 0; i < count; i++) {
                // VAR_LONG writes over the read value in place
                final long entry = wrapper.read(Types.VAR_LONG);
                final long state = m().blockState((int) (entry >>> 12));
                wrapper.write(Types.VAR_LONG, (state << 12) | (entry & 0xFFF));
            }
        });
        registerClientbound(ClientboundPackets26_3.BLOCK_EVENT, wrapper -> {
            wrapper.passthrough(Types.BLOCK_POSITION1_14);
            wrapper.passthrough(Types.UNSIGNED_BYTE);
            wrapper.passthrough(Types.UNSIGNED_BYTE);
            wrapper.write(Types.VAR_INT, Math.max(0, m().map("block", wrapper.read(Types.VAR_INT))));
        });
        registerClientbound(ClientboundPackets26_3.LEVEL_EVENT, wrapper -> {
            final int event = wrapper.passthrough(Types.INT);
            wrapper.passthrough(Types.BLOCK_POSITION1_14);
            final int data = wrapper.read(Types.INT);
            wrapper.write(Types.INT, event == LEVEL_EVENT_BLOCK_BREAK ? m().blockState(data) : data);
        });
        registerClientbound(ClientboundPackets26_3.LEVEL_CHUNK_WITH_LIGHT, wrapper -> {
            wrapper.passthrough(Types.INT);
            wrapper.passthrough(Types.INT);
            final int heightmaps = wrapper.passthrough(Types.VAR_INT);
            for (int i = 0; i < heightmaps; i++) {
                wrapper.passthrough(Types.VAR_INT);
                wrapper.passthrough(Types.LONG_ARRAY_PRIMITIVE);
            }
            wrapper.write(Types.BYTE_ARRAY_PRIMITIVE, Chunks26_4.rewriteSections(wrapper.read(Types.BYTE_ARRAY_PRIMITIVE)));
        });

        // --- items
        registerClientbound(ClientboundPackets26_3.CONTAINER_SET_CONTENT, wrapper -> {
            wrapper.passthrough(Types.VAR_INT);
            wrapper.passthrough(Types.VAR_INT);
            final int count = wrapper.passthrough(Types.VAR_INT);
            for (int i = 0; i < count; i++) {
                wrapper.write(Items26_4.ITEM, wrapper.read(Items26_4.ITEM));
            }
            wrapper.write(Items26_4.ITEM, wrapper.read(Items26_4.ITEM)); // carried
        });
        registerClientbound(ClientboundPackets26_3.CONTAINER_SET_SLOT, wrapper -> {
            wrapper.passthrough(Types.VAR_INT);
            wrapper.passthrough(Types.VAR_INT);
            wrapper.passthrough(Types.SHORT);
            wrapper.write(Items26_4.ITEM, wrapper.read(Items26_4.ITEM));
        });
        registerClientbound(ClientboundPackets26_3.SET_CURSOR_ITEM, wrapper -> wrapper.write(Items26_4.ITEM, wrapper.read(Items26_4.ITEM)));
        registerClientbound(ClientboundPackets26_3.SET_PLAYER_INVENTORY, wrapper -> {
            wrapper.passthrough(Types.VAR_INT);
            wrapper.write(Items26_4.ITEM, wrapper.read(Items26_4.ITEM));
        });
        registerClientbound(ClientboundPackets26_3.MERCHANT_OFFERS, wrapper -> {
            wrapper.passthrough(Types.VAR_INT);
            final int offers = wrapper.passthrough(Types.VAR_INT);
            for (int i = 0; i < offers; i++) {
                writeItemCost(wrapper, wrapper.read(VersionedTypes.V26_3.itemCost));
                wrapper.write(Items26_4.ITEM, wrapper.read(Items26_4.ITEM));
                final Item second = wrapper.read(VersionedTypes.V26_3.optionalItemCost);
                wrapper.write(Types.BOOLEAN, second != null);
                if (second != null) {
                    writeItemCost(wrapper, second);
                }
                wrapper.passthrough(Types.BOOLEAN); // out of stock
                wrapper.passthrough(Types.INT);
                wrapper.passthrough(Types.INT);
                wrapper.passthrough(Types.INT);
                wrapper.passthrough(Types.INT);
                wrapper.passthrough(Types.FLOAT);
                wrapper.passthrough(Types.INT);
            }
        });
        registerClientbound(ClientboundPackets26_3.OPEN_SCREEN, wrapper -> {
            wrapper.passthrough(Types.VAR_INT);
            wrapper.write(Types.VAR_INT, Math.max(0, m().map("menu", wrapper.read(Types.VAR_INT))));
        });

        // --- sounds and particles
        registerClientbound(ClientboundPackets26_3.SOUND, Protocol26_3To26_4::soundHolder);
        registerClientbound(ClientboundPackets26_3.SOUND_ENTITY, Protocol26_3To26_4::soundHolder);
        registerClientbound(ClientboundPackets26_3.LEVEL_PARTICLES, wrapper -> {
            wrapper.passthrough(Types.BOOLEAN);
            wrapper.passthrough(Types.BOOLEAN);
            wrapper.passthrough(Types.DOUBLE);
            wrapper.passthrough(Types.DOUBLE);
            wrapper.passthrough(Types.DOUBLE);
            wrapper.passthrough(Types.FLOAT);
            wrapper.passthrough(Types.FLOAT);
            wrapper.passthrough(Types.FLOAT);
            wrapper.passthrough(Types.FLOAT);
            wrapper.passthrough(Types.INT);
            writeParticle(wrapper, wrapper.read(VersionedTypes.V26_3.particle));
        });
        registerClientbound(ClientboundPackets26_3.EXPLODE, wrapper -> {
            wrapper.passthrough(Types.DOUBLE);
            wrapper.passthrough(Types.DOUBLE);
            wrapper.passthrough(Types.DOUBLE);
            wrapper.passthrough(Types.FLOAT); // radius
            wrapper.passthrough(Types.INT); // block count
            if (wrapper.read(Types.BOOLEAN)) { // player knockback: removed in 26.4
                wrapper.read(Types.DOUBLE);
                wrapper.read(Types.DOUBLE);
                wrapper.read(Types.DOUBLE);
            }
            final Particle particle = wrapper.read(VersionedTypes.V26_3.particle);
            final int holder = wrapper.read(Types.VAR_INT);
            String inlineSound = null;
            Float inlineRange = null;
            if (holder == 0) {
                inlineSound = wrapper.read(Types.STRING);
                inlineRange = wrapper.read(Types.OPTIONAL_FLOAT);
            }
            wrapper.read(Types.REMAINING_BYTES); // particle list and "play sound": not converted
            wrapper.write(Types.BOOLEAN, true);
            writeParticle(wrapper, particle);
            wrapper.write(Types.BOOLEAN, true);
            if (holder == 0) {
                wrapper.write(Types.VAR_INT, 0);
                wrapper.write(Types.STRING, inlineSound);
                wrapper.write(Types.OPTIONAL_FLOAT, inlineRange);
            } else {
                wrapper.write(Types.VAR_INT, Math.max(0, m().map("sound_event", holder - 1)) + 1);
            }
            wrapper.write(Types.VAR_INT, 0); // no extra particles
        });

        // --- other changed packets
        registerClientbound(ClientboundPackets26_3.TRANSFER, Protocol26_3To26_4::transfer);
        registerClientbound(ClientboundConfigurationPackets26_3.TRANSFER, Protocol26_3To26_4::transfer);
        registerClientbound(ClientboundPackets26_3.UPDATE_TAGS, Protocol26_3To26_4::tags);
        registerClientbound(ClientboundConfigurationPackets26_3.UPDATE_TAGS, Protocol26_3To26_4::tags);
        registerClientbound(ClientboundPackets26_3.COMMANDS, wrapper -> {
            // The command tree changed its argument types in 26.4; send an empty tree (commands still work, without suggestions)
            wrapper.read(Types.REMAINING_BYTES);
            wrapper.write(Types.VAR_INT, 1); // one node
            wrapper.write(Types.BYTE, (byte) 0); // root
            wrapper.write(Types.VAR_INT, 0); // no children
            wrapper.write(Types.VAR_INT, 0); // root index
        });
        cancelClientbound(ClientboundPackets26_3.AWARD_STATS);

        // 26.4 synchronises registries 26.3 did not have (block_sound_set, dispense_behavior), added a block
        // transformer the new dispense behaviors refer to, and new jukebox songs and sulfur cube archetypes
        registerClientbound(ClientboundConfigurationPackets26_3.REGISTRY_DATA, wrapper -> {
            final String registry = wrapper.passthrough(Types.STRING);
            final com.viaversion.viaversion.api.minecraft.RegistryEntry[] ours = Registries26_4.get().get(registry.contains(":") ? registry : "minecraft:" + registry);
            if (ours == null) {
                return;
            }
            final com.viaversion.viaversion.api.minecraft.RegistryEntry[] theirs = wrapper.read(Types.REGISTRY_ENTRY_ARRAY);
            wrapper.write(Types.REGISTRY_ENTRY_ARRAY, Registries26_4.combine(registry, theirs, ours));
            wrapper.user().get(Tracker.class).sentRegistries.add(registry.contains(":") ? registry : "minecraft:" + registry);
        });
        appendClientbound(ClientboundConfigurationPackets26_3.FINISH_CONFIGURATION, wrapper -> {
            final Tracker tracker = wrapper.user().get(Tracker.class);
            for (final Map.Entry<String, com.viaversion.viaversion.api.minecraft.RegistryEntry[]> registry : Registries26_4.get().entrySet()) {
                if (tracker.sentRegistries.contains(registry.getKey())) {
                    continue;
                }
                final PacketWrapper data = wrapper.create(ClientboundConfigurationPackets26_4.REGISTRY_DATA);
                data.write(Types.STRING, registry.getKey());
                data.write(Types.REGISTRY_ENTRY_ARRAY, registry.getValue());
                data.send(Protocol26_3To26_4.class);
            }
            tracker.sentRegistries.clear();
        }); // statistic ids would need every registry

        // --- serverbound
        registerServerbound(ServerboundPackets26_3.PLAYER_ACTION, wrapper -> {
            final int action = wrapper.read(Types.VAR_INT);
            // 26.4 added CANCEL_USE_ITEM (7) in front of SWAP_ITEM_WITH_OFFHAND and STAB
            wrapper.write(Types.VAR_INT, action == 7 ? 6 : action > 7 ? action - 1 : action);
        });
        registerServerbound(ServerboundPackets26_3.SET_CREATIVE_MODE_SLOT, wrapper -> {
            wrapper.passthrough(Types.SHORT);
            wrapper.write(VersionedTypes.V26_3.lengthPrefixedItem, wrapper.read(Items26_4.LENGTH_PREFIXED_ITEM_FROM_CLIENT));
        });
        registerServerbound(ServerboundPackets26_3.CONTAINER_CLICK, wrapper -> {
            wrapper.passthrough(Types.VAR_INT); // container
            wrapper.passthrough(Types.VAR_INT); // state id
            wrapper.passthrough(Types.SHORT); // slot
            wrapper.passthrough(Types.BYTE); // button
            wrapper.passthrough(Types.VAR_INT); // click type
            final int changed = wrapper.passthrough(Types.VAR_INT);
            for (int i = 0; i < changed; i++) {
                wrapper.passthrough(Types.SHORT);
                hashedItem(wrapper);
            }
            hashedItem(wrapper); // carried
        });
    }

    private static void spawnInfo(final PacketWrapper wrapper) {
        wrapper.passthrough(Types.VAR_INT); // dimension type
        wrapper.passthrough(Types.STRING); // dimension
        wrapper.read(Types.LONG); // seed: removed
        wrapper.passthrough(Types.VAR_INT); // game type
        wrapper.passthrough(Types.VAR_INT); // previous game type
        wrapper.read(Types.BOOLEAN); // debug world: removed
        // flat, last death location, portal cooldown, sea level (and the rest) stay as they are
    }

    private static void soundHolder(final PacketWrapper wrapper) {
        final int holder = wrapper.read(Types.VAR_INT);
        if (holder == 0) {
            wrapper.write(Types.VAR_INT, 0);
            return; // inline sound: identifier and range follow unchanged
        }
        final int mapped = m().map("sound_event", holder - 1);
        if (mapped < 0) {
            wrapper.cancel();
            return;
        }
        wrapper.write(Types.VAR_INT, mapped + 1);
    }

    private static void transfer(final PacketWrapper wrapper) {
        wrapper.passthrough(Types.STRING);
        wrapper.passthrough(Types.VAR_INT);
        wrapper.write(Types.VAR_INT, 0); // no properties
    }

    private static void tags(final PacketWrapper wrapper) {
        final int registries = wrapper.passthrough(Types.VAR_INT);
        for (int r = 0; r < registries; r++) {
            final String registry = wrapper.passthrough(Types.STRING);
            final String key = switch (registry.startsWith("minecraft:") ? registry.substring(10) : registry) {
                case "block" -> "block";
                case "item" -> "item";
                case "entity_type" -> "entity_type";
                case "fluid" -> "fluid";
                case "game_event" -> "game_event";
                case "mob_effect" -> "mob_effect";
                case "potion" -> "potion";
                case "block_entity_type" -> "block_entity_type";
                default -> null;
            };
            final int tags = wrapper.passthrough(Types.VAR_INT);
            for (int t = 0; t < tags; t++) {
                wrapper.passthrough(Types.STRING);
                final int[] ids = wrapper.read(Types.VAR_INT_ARRAY_PRIMITIVE);
                if (key != null) {
                    int kept = 0;
                    final int[] mapped = new int[ids.length];
                    for (final int id : ids) {
                        final int n = m().map(key, id);
                        if (n >= 0) {
                            mapped[kept++] = n;
                        }
                    }
                    wrapper.write(Types.VAR_INT_ARRAY_PRIMITIVE, java.util.Arrays.copyOf(mapped, kept));
                } else {
                    wrapper.write(Types.VAR_INT_ARRAY_PRIMITIVE, ids);
                }
            }
        }
    }

    private static void writeItemCost(final PacketWrapper wrapper, final Item cost) {
        wrapper.write(Types.VAR_INT, Math.max(0, m().map("item", cost.identifier())));
        wrapper.write(Types.VAR_INT, cost.amount());
        final var data = cost.dataContainer().data().values();
        int count = 0;
        for (final var value : data) {
            if (value.isPresent() && m().map("data_component_type", value.id()) >= 0) {
                count++;
            }
        }
        wrapper.write(Types.VAR_INT, count);
        for (final var value : data) {
            final int newId = m().map("data_component_type", value.id());
            if (!value.isPresent() || newId < 0) {
                continue;
            }
            wrapper.write(Types.VAR_INT, newId);
            final ByteBuf raw = Unpooled.buffer();
            try {
                value.write(raw);
                final byte[] bytes = new byte[raw.readableBytes()];
                raw.readBytes(bytes);
                wrapper.write(Types.REMAINING_BYTES, Items26_4.toClientComponent(m().name("data_component_type", value.id()), bytes));
            } finally {
                raw.release();
            }
        }
    }

    /** Particle with 26.4 ids: the type, block states in its options and items in its options. */
    private static void writeParticle(final PacketWrapper wrapper, final Particle particle) {
        final ByteBuf out = Unpooled.buffer();
        try {
            writeParticle(out, particle);
            final byte[] bytes = new byte[out.readableBytes()];
            out.readBytes(bytes);
            wrapper.write(Types.REMAINING_BYTES, bytes);
        } finally {
            out.release();
        }
    }

    @SuppressWarnings({"unchecked", "rawtypes"})
    static void writeParticle(final ByteBuf out, final Particle particle) {
        final String name = m().name("particle_type", particle.id());
        Types.VAR_INT.writePrimitive(out, Math.max(0, m().map("particle_type", particle.id())));
        final boolean blockParticle = name != null && switch (name) {
            case "minecraft:block", "minecraft:block_marker", "minecraft:falling_dust", "minecraft:dust_pillar", "minecraft:block_crumble" -> true;
            default -> false;
        };
        for (int i = 0; i < particle.getArguments().size(); i++) {
            final Particle.ParticleData data = particle.getArguments().get(i);
            if (data.getValue() instanceof Item item) {
                Items26_4.writeItem(out, item, false);
            } else if (blockParticle && i == 0 && data.getValue() instanceof Integer state) {
                Types.VAR_INT.writePrimitive(out, m().blockState(state));
            } else {
                ((Type) data.getType()).write(out, data.getValue());
            }
        }
    }

    @SuppressWarnings({"unchecked", "rawtypes"})
    private static void writeEntityDataValue(final ByteBuf out, final EntityData data) {
        final Object value = data.getValue();
        final var types = VersionedTypes.V26_3.entityDataTypes;
        if (data.dataType() == types.itemType) {
            Items26_4.writeItem(out, (Item) value, false);
        } else if (data.dataType() == types.blockStateType) {
            Types.VAR_INT.writePrimitive(out, m().blockState((Integer) value));
        } else if (data.dataType() == types.optionalBlockStateType) {
            final int state = (Integer) value;
            Types.VAR_INT.writePrimitive(out, state == 0 ? 0 : m().blockState(state));
        } else if (data.dataType() == types.particleType) {
            writeParticle(out, (Particle) value);
        } else if (data.dataType() == types.particlesType) {
            final Particle[] particles = (Particle[]) value;
            Types.VAR_INT.writePrimitive(out, particles.length);
            for (final Particle particle : particles) {
                writeParticle(out, particle);
            }
        } else {
            ((Type) data.dataType().type()).write(out, value);
        }
    }

    /** Hashed item from the 26.4 client (container clicks): item and component ids back to 26.3. */
    private static void hashedItem(final PacketWrapper wrapper) {
        if (!wrapper.passthrough(Types.BOOLEAN)) {
            return;
        }
        wrapper.write(Types.VAR_INT, Math.max(0, m().unmap("item", wrapper.read(Types.VAR_INT))));
        wrapper.passthrough(Types.VAR_INT); // count
        final int added = wrapper.read(Types.VAR_INT);
        final Map<Integer, Integer> components = new HashMap<>();
        for (int i = 0; i < added; i++) {
            final int id = m().unmap("data_component_type", wrapper.read(Types.VAR_INT));
            final int hash = wrapper.read(Types.INT);
            if (id >= 0) {
                components.put(id, hash);
            }
        }
        wrapper.write(Types.VAR_INT, components.size());
        for (final Map.Entry<Integer, Integer> entry : components.entrySet()) {
            wrapper.write(Types.VAR_INT, entry.getKey());
            wrapper.write(Types.INT, entry.getValue());
        }
        final int removed = wrapper.read(Types.VAR_INT);
        final int[] removedIds = new int[removed];
        int kept = 0;
        for (int i = 0; i < removed; i++) {
            final int id = m().unmap("data_component_type", wrapper.read(Types.VAR_INT));
            if (id >= 0) {
                removedIds[kept++] = id;
            }
        }
        wrapper.write(Types.VAR_INT, kept);
        for (int i = 0; i < kept; i++) {
            wrapper.write(Types.VAR_INT, removedIds[i]);
        }
    }

    @Override
    public void init(final UserConnection connection) {
        connection.put(new Tracker());
    }

    @Override
    protected PacketTypesProvider<ClientboundPacket26_3, ClientboundPacket26_4, ServerboundPacket26_3, ServerboundPacket26_3> createPacketTypesProvider() {
        return new SimplePacketTypesProvider<>(
            packetTypeMap(unmappedClientboundPacketType, ClientboundPackets26_3.class, ClientboundConfigurationPackets26_3.class),
            packetTypeMap(mappedClientboundPacketType, ClientboundPackets26_4.class, ClientboundConfigurationPackets26_4.class),
            packetTypeMap(mappedServerboundPacketType, ServerboundPackets26_3.class, ServerboundConfigurationPackets1_21_9.class),
            packetTypeMap(unmappedServerboundPacketType, ServerboundPackets26_3.class, ServerboundConfigurationPackets1_21_9.class)
        );
    }

    /** Entity types by entity id (for falling blocks and the shifted zombie villager data). */
    public static final class Tracker implements StorableObject {
        final Map<Integer, Integer> types = new HashMap<>();
        final java.util.Set<String> sentRegistries = new java.util.HashSet<>();
        int playerId = -1;
    }
}
