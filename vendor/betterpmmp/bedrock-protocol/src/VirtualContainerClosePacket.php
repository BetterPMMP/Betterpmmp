<?php

/*
 * This file is part of BedrockProtocol.
 * Copyright (C) 2014-2022 PocketMine Team <https://github.com/pmmp/BedrockProtocol>
 *
 * BedrockProtocol is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

declare(strict_types=1);

namespace pocketmine\network\mcpe\protocol;

use pmmp\encoding\Byte;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\serializer\CommonTypes;

class VirtualContainerClosePacket extends DataPacket implements ClientboundPacket, ServerboundPacket{
	public const NETWORK_ID = ProtocolInfo::VIRTUAL_CONTAINER_CLOSE_PACKET;

	public int $sessionId;
	public int $kind;
	public int $cause;

	/**
	 * @generate-create-func
	 */
	public static function create(int $sessionId, int $kind, int $cause) : self{
		$result = new self;
		$result->sessionId = $sessionId;
		$result->kind = $kind;
		$result->cause = $cause;
		return $result;
	}

	protected function decodePayload(ByteBufferReader $in) : void{
		$this->sessionId = VarInt::readUnsignedLong($in);
		$this->kind = Byte::readUnsigned($in);
		$this->cause = Byte::readUnsigned($in);
	}

	protected function encodePayload(ByteBufferWriter $out) : void{
		VarInt::writeUnsignedLong($out, $this->sessionId);
		Byte::writeUnsigned($out, $this->kind);
		Byte::writeUnsigned($out, $this->cause);
	}

	public function handle(PacketHandlerInterface $handler) : bool{
		return $handler->handleVirtualContainerClose($this);
	}
}
