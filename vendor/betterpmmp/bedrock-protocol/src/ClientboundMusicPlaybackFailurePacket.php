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

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\serializer\CommonTypes;

class ClientboundMusicPlaybackFailurePacket extends DataPacket implements ClientboundPacket{
	public const NETWORK_ID = ProtocolInfo::CLIENTBOUND_MUSIC_PLAYBACK_FAILURE_PACKET;

	public array $failures;

	/**
	 * @generate-create-func
	 */
	public static function create(array $failures) : self{
		$result = new self;
		$result->failures = $failures;
		return $result;
	}

	protected function decodePayload(ByteBufferReader $in) : void{
		$this->failures = CommonTypes::readList($in, static fn(ByteBufferReader $in) : array => [CommonTypes::getString($in), CommonTypes::getString($in)]);
	}

	protected function encodePayload(ByteBufferWriter $out) : void{
		CommonTypes::writeList($out, $this->failures, static function(ByteBufferWriter $out, array $v) : void{
			CommonTypes::putString($out, $v[0]);
			CommonTypes::putString($out, $v[1]);
		});
	}

	public function handle(PacketHandlerInterface $handler) : bool{
		return $handler->handleClientboundMusicPlaybackFailure($this);
	}
}
