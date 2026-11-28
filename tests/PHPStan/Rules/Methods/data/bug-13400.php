<?php declare(strict_types = 1);

namespace Bug13400;

class Block{}
class BlockStateWriter{}

/**
 * @phpstan-template TBlock of Block
 */
interface Property{
	/**
	 * @phpstan-param TBlock $block
	 */
	public function serialize(Block $block, BlockStateWriter $out) : void;
}
/**
 * @phpstan-template TBlock of Block
 * @phpstan-implements Property<TBlock>
 */
class EnumProperty implements Property{
	#[\Override]
	public function serialize(Block $block, BlockStateWriter $out) : void{}
}

class BlockSerializerDeserializerRegistrar{
	/**
	 * Block type must be accepted by the closure
	 *
	 * @phpstan-template TClosureAccept of Block
	 * @phpstan-template TBlockType of TClosureAccept
	 * @phpstan-param TBlockType $block
	 * @phpstan-param \Closure(TClosureAccept) : BlockStateWriter $serializer
	 */
	private function map(Block $block, \Closure $serializer) : void{
		$serializer($block); //this should work, the types prove that the parameter is accepted
	}

	/**
	 * @param Property[] $properties
	 *
	 * @phpstan-template TAccept of Block
	 * @phpstan-template TBlock of TAccept
	 * @phpstan-param TBlock $block
	 * @phpstan-param list<Property<TAccept>> $properties
	 */
	public function mapMatrixFlattened(
		Block $block,
		array $properties = []
	) : void{

		$this->map($block, function(Block $block) use ($properties) : BlockStateWriter{
			//serialize properties into the ID
			$idWriter = new BlockStateWriter();
			foreach($properties as $idProperty){
				//this should work, the types prove it
				$idProperty->serialize($block, $idWriter);
			}

			return $idWriter;
		});
	}
}
