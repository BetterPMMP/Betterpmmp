<?php

/*
 * BetterPMMP - Bedrock multi-version support.
 * LGPL-3.0-or-later, like the surrounding PocketMine-derived core.
 */

declare(strict_types=1);

namespace pocketmine\network\mcpe\multiversion;

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\Packet;
use pocketmine\network\mcpe\protocol\PacketPool;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use function array_key_first;
use function file_get_contents;
use function hash;
use function in_array;
use function intdiv;
use function is_int;
use function constant;
use function defined;
use function is_array;
use function is_object;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Lets Bedrock clients of an older version join. BetterPMMP speaks the newest protocol; for a player with an
 * older client every packet is decoded with the protocol library of the newest version, copied field by field
 * into the matching class of the older library (same class names - fields that are new are dropped, fields that
 * are gone get an empty value), and encoded in the older format - and the other way for packets from the player.
 * Packets that the older version does not have are not sent to it.
 *
 * Each older version is a copy of its protocol library under its own namespace (multiversion\v<protocol>).
 */
final class ProtocolTranslator{

	private const NEW_NS = "pocketmine\\network\\mcpe\\protocol\\";

	/** protocol => [namespace of its protocol library, Minecraft version] */
	public const SUPPORTED = [
		2225 => ["pocketmine\\network\\mcpe\\multiversion\\v2225\\", "1.26.60"],
		2193 => ["pocketmine\\network\\mcpe\\multiversion\\v2193\\", "1.26.50"],
	];

	public static function isSupported(int $protocol) : bool{
		return isset(self::SUPPORTED[$protocol]);
	}

	/** Minecraft versions that can join, for messages. */
	public static function versionOf(int $protocol) : ?string{
		return self::SUPPORTED[$protocol][1] ?? null;
	}

	/** Big packets that are the same for all players; the last translation of each is kept. */
	private const CACHED_PACKETS = [
		ProtocolInfo::CRAFTING_DATA_PACKET,
		ProtocolInfo::CREATIVE_CONTENT_PACKET,
		ProtocolInfo::ITEM_REGISTRY_PACKET,
		ProtocolInfo::BIOME_DEFINITION_LIST_PACKET,
		ProtocolInfo::AVAILABLE_ACTOR_IDENTIFIERS_PACKET,
	];
	private const CACHE_MIN_SIZE = 4096;

	/** @var array<string, array{string, ?string}> protocol:packet id => [hash of the original, translation] */
	private static array $cache = [];

	private string $oldNs;

	public function __construct(private int $protocol){
		$this->oldNs = self::SUPPORTED[$protocol][0] ?? throw new \InvalidArgumentException("Protocol $protocol is not supported");
	}

	public function getProtocol() : int{
		return $this->protocol;
	}

	/** A packet from the server for the older client; null = the older version has no such packet. */
	public function toClient(string $buffer) : ?string{
		$packet = PacketPool::getInstance()->getPacket($buffer);
		if($packet === null){
			return null;
		}
		if(strlen($buffer) < self::CACHE_MIN_SIZE || !in_array($packet->pid(), self::CACHED_PACKETS, true)){
			return $this->translateToClient($packet, $buffer);
		}
		//every joining player gets the same data, and translating the recipes alone takes most of a second
		$key = $this->protocol . ":" . $packet->pid();
		$hash = hash("xxh128", $buffer);
		if((self::$cache[$key][0] ?? null) !== $hash){
			self::$cache[$key] = [$hash, $this->translateToClient($packet, $buffer)];
		}
		return self::$cache[$key][1];
	}

	private function translateToClient(Packet $packet, string $buffer) : ?string{
		$packet->decode(new ByteBufferReader($buffer));
		$old = $this->convert($packet, self::NEW_NS, $this->oldNs);
		if(!is_object($old)){
			return null;
		}
		$this->fixCommandTypes($old, true);
		$this->fixBlockIds($old);
		$writer = new ByteBufferWriter();
		$old->encode($writer);
		return $writer->getData();
	}

	/** A packet from the older client for the server; null = the server cannot understand it. */
	public function toServer(string $buffer) : ?string{
		/** @var class-string $poolClass */
		$poolClass = $this->oldNs . "PacketPool";
		$packet = $poolClass::getInstance()->getPacket($buffer);
		if($packet === null){
			return null;
		}
		$packet->decode(new ByteBufferReader($buffer));
		$this->walkBlockIds($packet, 0, true); //block ids of the older client back to the server's
		$new = $this->convert($packet, $this->oldNs, self::NEW_NS);
		if(!$new instanceof Packet){
			return null;
		}
		$writer = new ByteBufferWriter();
		$new->encode($writer);
		return $writer->getData();
	}

	// ---------------------------------------------------------------- field copying

	/** @var array<string, \ReflectionProperty[]> */
	private static array $propertyCache = [];

	/** @return \ReflectionProperty[] by name, own and inherited (also private ones of parents) */
	private static function properties(string $class) : array{
		if(isset(self::$propertyCache[$class])){
			return self::$propertyCache[$class];
		}
		$result = [];
		for($r = new \ReflectionClass($class); $r !== false; $r = $r->getParentClass()){
			foreach($r->getProperties() as $property){
				if(!$property->isStatic() && !isset($result[$property->getName()])){
					$result[$property->getName()] = $property;
				}
			}
		}
		return self::$propertyCache[$class] = $result;
	}

	private function convert(mixed $value, string $fromNs, string $toNs, int $depth = 0) : mixed{
		if($depth > 64){
			throw new \RuntimeException("Structure too deep");
		}
		if(is_array($value)){
			$result = [];
			foreach($value as $key => $element){
				$result[$key] = $this->convert($element, $fromNs, $toNs, $depth + 1);
			}
			return $result;
		}
		if(!is_object($value)){
			return $value;
		}
		$class = $value::class;
		if(!str_starts_with($class, $fromNs)){
			return $value; //Vector3, NBT, UUIDs ... are shared
		}
		$target = $toNs . substr($class, strlen($fromNs));
		if($value instanceof \UnitEnum){
			if(!enum_exists($target)){
				return null;
			}
			return defined($target . "::" . $value->name) ? constant($target . "::" . $value->name) : ($target::cases()[0] ?? null);
		}
		if(!class_exists($target)){
			return null;
		}
		$result = (new \ReflectionClass($target))->newInstanceWithoutConstructor();
		$sourceProperties = self::properties($class);
		foreach(self::properties($target) as $name => $property){
			$source = $sourceProperties[$name] ?? null;
			if($source !== null && $source->isInitialized($value)){
				$converted = $this->convert($source->getValue($value), $fromNs, $toNs, $depth + 1);
				if($converted !== null || $property->getType()?->allowsNull() !== false){
					$property->setValue($result, $converted);
					continue;
				}
			}
			if(!$property->isInitialized($result)){
				$default = $this->emptyValue($property->getType(), $toNs, $depth);
				if($default !== null || $property->getType()?->allowsNull() === true){
					$property->setValue($result, $default);
				}
			}
		}
		return $result;
	}

	/** Value for a field the other version does not have. */
	private function emptyValue(?\ReflectionType $type, string $ns, int $depth) : mixed{
		if(!$type instanceof \ReflectionNamedType){
			return null;
		}
		if($type->allowsNull()){
			return null;
		}
		$name = $type->getName();
		return match($name){
			"int" => 0,
			"float" => 0.0,
			"string" => "",
			"bool" => false,
			"array" => [],
			Vector3::class => Vector3::zero(),
			CompoundTag::class => CompoundTag::create(),
			UuidInterface::class => Uuid::fromString(Uuid::NIL),
			default => $this->emptyObject($name, $ns, $depth),
		};
	}

	private function emptyObject(string $class, string $ns, int $depth) : mixed{
		if(!str_starts_with($class, $ns) || $depth > 8){
			return null;
		}
		if(enum_exists($class)){
			return $class::cases()[0] ?? null;
		}
		if(!class_exists($class) || (new \ReflectionClass($class))->isAbstract()){
			return null;
		}
		$object = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
		foreach(self::properties($class) as $property){
			if(!$property->isInitialized($object)){
				$default = $this->emptyValue($property->getType(), $ns, $depth + 1);
				if($default !== null || $property->getType()?->allowsNull() === true){
					$property->setValue($object, $default);
				}
			}
		}
		return $object;
	}

	// ---------------------------------------------------------------- numbers that moved between versions

	/** @var array<string, array<int, int>> namespace => new command parameter type id => old id */
	private static array $commandTypeMap = [];

	/**
	 * Command parameter types are plain numbers, and Mojang inserted new ones in the middle: map them by name.
	 */
	private function fixCommandTypes(object $packet, bool $toClient) : void{
		if(!str_ends_with($packet::class, "\\AvailableCommandsPacket")){
			return;
		}
		$map = self::$commandTypeMap[$this->oldNs] ??= $this->buildCommandTypeMap();
		$this->walkCommandParameters($packet, $map, 0);
	}

	/** @return array<int, int> */
	private function buildCommandTypeMap() : array{
		$new = (new \ReflectionClass(self::NEW_NS . "types\\command\\CommandParameterTypes"))->getConstants();
		$old = (new \ReflectionClass($this->oldNs . "types\\command\\CommandParameterTypes"))->getConstants();
		$fallback = $old["ID"] ?? array_key_first($old);
		$map = [];
		foreach($new as $name => $id){
			if(is_int($id)){
				$map[$id] = isset($old[$name]) && is_int($old[$name]) ? $old[$name] : (is_int($fallback) ? $fallback : 0);
			}
		}
		return $map;
	}

	/** @param array<int, int> $map */
	private function walkCommandParameters(mixed $value, array $map, int $depth) : void{
		if($depth > 12){
			return;
		}
		if(is_array($value)){
			foreach($value as $element){
				$this->walkCommandParameters($element, $map, $depth + 1);
			}
			return;
		}
		if(!is_object($value) || !str_starts_with($value::class, $this->oldNs)){
			return;
		}
		$properties = self::properties($value::class);
		if(isset($properties["typeInfo"]) && $properties["typeInfo"]->isInitialized($value)){
			$info = $properties["typeInfo"]->getValue($value);
			//plain types only: ARG_FLAG_VALID without enum, postfix or soft enum
			if(is_int($info) && ($info & 0x100000) !== 0 && ($info & (0x200000 | 0x1000000 | 0x4000000)) === 0){
				$type = $info & 0xffff;
				$properties["typeInfo"]->setValue($value, ($info & ~0xffff) | ($map[$type] ?? $type));
			}
		}
		foreach($properties as $property){
			if($property->isInitialized($value)){
				$inner = $property->getValue($value);
				if(is_array($inner) || is_object($inner)){
					$this->walkCommandParameters($inner, $map, $depth + 1);
				}
			}
		}
	}

	// ---------------------------------------------------------------- block runtime ids

	/** @var array<int, array<int, int>> protocol => server block network id => id of the older client */
	private static array $blockMaps = [];

	/**
	 * Block ids are positions in the block list; newer versions add blocks, so the ids move. The older
	 * version's list (resources/multiversion/<protocol>/canonical_block_states.nbt) is put in the same order as
	 * the client does (custom blocks sorted in like on the server) and every server id is looked up by its state.
	 * @return array<int, int>
	 */
	private function blockMap() : array{
		if(isset(self::$blockMaps[$this->protocol])){
			return self::$blockMaps[$this->protocol];
		}
		$file = \Symfony\Component\Filesystem\Path::join(\pocketmine\RESOURCE_PATH, "multiversion", (string) $this->protocol, "canonical_block_states.nbt");
		$entries = [];
		foreach(\pocketmine\network\mcpe\convert\BlockStateDictionary::loadPaletteFromString((string) file_get_contents($file)) as $data){
			$entries[] = new \pocketmine\network\mcpe\convert\BlockStateDictionaryEntry($data->getName(), $data->getStates(), 0);
		}
		//the server sends block network hashes: same state => same id in every version, only states the older client lacks change
		$old = \pocketmine\block\custom\CustomBlocks::extendDictionary(new \pocketmine\network\mcpe\convert\BlockStateDictionary($entries))->withHashedIds();
		$oldIndex = [];
		$firstOfName = [];
		foreach($old->getStates() as $id => $entry){
			$oldIndex[$entry->getStateName() . "|" . $entry->getRawStateProperties()] = $id;
			$firstOfName[$entry->getStateName()] ??= $id;
		}
		$fallback = $firstOfName["minecraft:info_update"] ?? $firstOfName["minecraft:air"] ?? 0;
		$map = [];
		$server = \pocketmine\network\mcpe\convert\TypeConverter::getInstance()->getBlockTranslator()->getBlockStateDictionary();
		foreach($server->getStates() as $id => $entry){
			//unknown states of known blocks: the default state; blocks the older version does not have: "update!" block
			$map[$id] = $oldIndex[$entry->getStateName() . "|" . $entry->getRawStateProperties()] ?? $firstOfName[$entry->getStateName()] ?? $fallback;
		}
		return self::$blockMaps[$this->protocol] = $map;
	}

	private function mapBlock(int $id) : int{
		return $this->blockMap()[\pocketmine\network\mcpe\convert\BlockStateDictionary::normalizeId($id)] ?? $id;
	}

	/** @var array<int, array<int, int>> protocol => older client's block id => server id */
	private static array $reverseBlockMaps = [];

	private function unmapBlock(int $id) : int{
		if(!isset(self::$reverseBlockMaps[$this->protocol])){
			$reverse = [];
			foreach($this->blockMap() as $serverId => $oldId){
				$reverse[$oldId] ??= $serverId; //the first (exact) server state for each id of the older client
			}
			self::$reverseBlockMaps[$this->protocol] = $reverse;
		}
		return self::$reverseBlockMaps[$this->protocol][\pocketmine\network\mcpe\convert\BlockStateDictionary::normalizeId($id)] ?? $id;
	}

	private const BLOCK_SOUNDS = ["place" => true, "break" => true, "hit" => true, "land" => true, "step" => true, "fall" => true, "heavy.step" => true, "item.use.on" => true, "break.block" => true];

	/** Block ids in a packet for the older client: chunks, block updates, items, particles, sounds, falling blocks. */
	private function fixBlockIds(object $packet) : void{
		$short = substr($packet::class, strlen($this->oldNs));
		switch($short){
			case "LevelChunkPacket":
				$this->fixChunk($packet);
				return;
			case "LevelEventPacket":
				$event = $packet->eventId;
				if($event === 2001 || $event === 2021){ //destroy particles
					$packet->eventData = $this->mapBlock($packet->eventData);
				}elseif($event === 2014 || ($event >= 3603 && $event <= 3608)){ //punch block (runtime id | face << 24)
					$packet->eventData = ($packet->eventData & ~0xffffff) | $this->mapBlock($packet->eventData & 0xffffff);
				}elseif(($event & 0x4000) !== 0 && in_array($event & ~0x4000, [4, 21, 33, 88], true)){ //particles showing a block
					$packet->eventData = $this->mapBlock($packet->eventData);
				}
				return;
			case "LevelSoundEventPacket":
				if(isset(self::BLOCK_SOUNDS[$packet->sound]) && $packet->extraData >= 0){
					$packet->extraData = $this->mapBlock($packet->extraData);
				}
				return;
			case "AddActorPacket":
				if($packet->type === "minecraft:falling_block" && isset($packet->metadata[2])){ //variant = block
					$property = $packet->metadata[2];
					$valueProperty = self::properties($property::class)["value"] ?? null;
					if($valueProperty !== null && is_int($valueProperty->getValue($property))){
						$valueProperty->setValue($property, $this->mapBlock($valueProperty->getValue($property)));
					}
				}
				break;
		}
		$this->walkBlockIds($packet, 0);
	}

	/** Every "blockRuntimeId" field (item stacks, block updates). */
	private function walkBlockIds(mixed $value, int $depth, bool $toServer = false) : void{
		if($depth > 16){
			return;
		}
		if(is_array($value)){
			foreach($value as $element){
				if(is_object($element) || is_array($element)){
					$this->walkBlockIds($element, $depth + 1, $toServer);
				}
			}
			return;
		}
		if(!is_object($value) || !str_starts_with($value::class, $this->oldNs)){
			return;
		}
		foreach(self::properties($value::class) as $name => $property){
			if(!$property->isInitialized($value)){
				continue;
			}
			$inner = $property->getValue($value);
			if($name === "blockRuntimeId" && is_int($inner) && $inner > 0){
				$property->setValue($value, $toServer ? $this->unmapBlock($inner) : $this->mapBlock($inner));
			}elseif(is_object($inner) || is_array($inner)){
				$this->walkBlockIds($inner, $depth + 1, $toServer);
			}
		}
	}

	/** Rewrites the block palettes of the sub chunks in a chunk; everything else is copied. */
	private function fixChunk(object $packet) : void{
		$props = self::properties($packet::class);
		$count = $props["subChunkCount"]->getValue($packet);
		$payload = $props["extraPayload"]->getValue($packet);
		if($count <= 0 || $payload === ""){
			return;
		}
		$in = new ByteBufferReader($payload);
		$out = new ByteBufferWriter();
		try{
			for($i = 0; $i < $count; ++$i){
				$version = \pmmp\encoding\Byte::readUnsigned($in);
				\pmmp\encoding\Byte::writeUnsigned($out, $version);
				$layers = \pmmp\encoding\Byte::readUnsigned($in);
				\pmmp\encoding\Byte::writeUnsigned($out, $layers);
				if($version === 9){
					\pmmp\encoding\Byte::writeUnsigned($out, \pmmp\encoding\Byte::readUnsigned($in)); //sub chunk index
				}
				for($l = 0; $l < $layers; ++$l){
					$header = \pmmp\encoding\Byte::readUnsigned($in);
					\pmmp\encoding\Byte::writeUnsigned($out, $header);
					$bits = $header >> 1;
					if($bits !== 0){
						$perWord = intdiv(32, $bits);
						$out->writeByteArray($in->readByteArray(intdiv(4096 + $perWord - 1, $perWord) * 4));
						$size = \pmmp\encoding\VarInt::readSignedInt($in);
						\pmmp\encoding\VarInt::writeSignedInt($out, $size);
					}else{
						$size = 1;
					}
					for($p = 0; $p < $size; ++$p){
						\pmmp\encoding\VarInt::writeSignedInt($out, $this->mapBlock(\pmmp\encoding\VarInt::readSignedInt($in)));
					}
				}
			}
			$out->writeByteArray($in->readByteArray($in->getUnreadLength())); //biomes, border blocks, block entities
		}catch(\Throwable){
			return; //unexpected format: leave the chunk as it is
		}
		$props["extraPayload"]->setValue($packet, $out->getData());
	}
}
