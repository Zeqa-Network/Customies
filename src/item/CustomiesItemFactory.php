<?php
declare(strict_types=1);

namespace customiesdevs\customies\item;

use Closure;
use customiesdevs\customies\SharedRegistry;
use customiesdevs\customies\util\NBT;
use InvalidArgumentException;
use pocketmine\block\Block;
use pocketmine\data\bedrock\item\BlockItemIdMap;
use pocketmine\data\bedrock\item\SavedItemData;
use pocketmine\inventory\CreativeCategory;
use pocketmine\inventory\CreativeGroup;
use pocketmine\inventory\CreativeInventory;
use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use pocketmine\lang\Translatable;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\serializer\ItemTypeDictionary;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\network\mcpe\protocol\types\ItemTypeEntry;
use pocketmine\utils\AssumptionFailedError;
use pocketmine\utils\SingletonTrait;
use pocketmine\world\format\io\GlobalItemDataHandlers;
use ReflectionClass;
use RuntimeException;

use function array_slice;
use function array_values;
use function count;
use function usort;

final class CustomiesItemFactory {
	use SingletonTrait;

	/**
	 * @var ItemTypeEntry[]
	 */
	private array $itemTableEntries = [];
	/** @var list<array{string, int, ItemTypeEntry}> */
	private array $mappings = [];
	private bool $listenerRegistered = false;
	private ?int $sortedMappings = null;
	private bool $componentTreesDropped = false;
	private array $groups = [];

	/**
	 * Get a custom item from its identifier. An exception will be thrown if the item is not registered.
	 */
	public function get(string $identifier, int $amount = 1): Item {
		$item = StringToItemParser::getInstance()->parse($identifier);
		if($item === null) {
			throw new InvalidArgumentException("Custom item " . $identifier . " is not registered");
		}
		return $item->setCount($amount);
	}

	private function loadGroups() : void {
		if($this->groups !== []){
			return;
		}
		foreach(CreativeInventory::getInstance()->getAllEntries() as $entry){
			$group = $entry->getGroup();
			if($group !== null){
				$this->groups[$group->getName()->getText()] = $group;
			}
		}
	}

	/**
	 * Returns custom item entries
	 * @return ItemTypeEntry[]
	 */
	public function getItemTableEntries(): array {
		return array_values($this->itemTableEntries);
	}

	/**
	 * Registers the item to the item factory and assigns it an ID. It also updates the required mappings and stores the
	 * item components if present.
	 * @phpstan-param class-string $className
	 */
	public function registerItem(Closure $itemFunc, string $identifier, ?CreativeInventoryInfo $creativeInfo = null): void {
		$item = $itemFunc();
		if(!$item instanceof Item) {
			throw new InvalidArgumentException("Class returned from closure is not a Item");
		}
		$itemId = SharedRegistry::getInstance()->getItemId($identifier, $item->getTypeId());

		GlobalItemDataHandlers::getDeserializer()->map($identifier, fn() => clone $item);
		GlobalItemDataHandlers::getSerializer()->map($item, fn() => new SavedItemData($identifier));

		StringToItemParser::getInstance()->register($identifier, fn() => clone $item);

		// This is where the components are added to the item
		$componentBased = $item instanceof ItemComponents;
		$nbt = $this->createItemNbt($item, $identifier, $itemId, $creativeInfo);

		if($creativeInfo !== null){
			$this->loadGroups();
			if($creativeInfo->getCategory() === CreativeInventoryInfo::CATEGORY_ALL || $creativeInfo->getCategory() === CreativeInventoryInfo::CATEGORY_COMMANDS){
				return;
			}

			$group = $this->groups[$creativeInfo->getGroup()] ?? ($creativeInfo->getGroup() !== "" && $creativeInfo->getGroup() !== CreativeInventoryInfo::NONE ? new CreativeGroup(
				new Translatable($creativeInfo->getGroup()),
				$item
			) : null);

			if($group !== null){
				$this->groups[$group->getName()->getText()] = $group;
			}

			$category = match ($creativeInfo->getCategory()) {
				CreativeInventoryInfo::CATEGORY_CONSTRUCTION => CreativeCategory::CONSTRUCTION,
				CreativeInventoryInfo::CATEGORY_ITEMS => CreativeCategory::ITEMS,
				CreativeInventoryInfo::CATEGORY_NATURE => CreativeCategory::NATURE,
				CreativeInventoryInfo::CATEGORY_EQUIPMENT => CreativeCategory::EQUIPMENT,
				default => throw new AssumptionFailedError("Unknown category")
			};

			CreativeInventory::getInstance()->add($item, $category, $group);
		}	

		$this->itemTableEntries[$identifier] = $entry = new ItemTypeEntry($identifier, $itemId, $componentBased, $componentBased ? 1 : 0, new CacheableNbt($nbt));
		SharedRegistry::getInstance()->checkItem($entry);
		$this->registerCustomItemMapping($identifier, $itemId, $entry);
	}

	/**
	 * Creates the NBT data for the item.
	 */
	private function createItemNbt(Item $item, string $identifier, int $itemId, ?CreativeInventoryInfo $creativeInfo): CompoundTag {
		$components = CompoundTag::create();
		$properties = CompoundTag::create();

		if ($item instanceof ItemComponents) {
			foreach ($item->getComponents() as $component) {
				$tag = NBT::getTagType($component->getValue());
				if ($tag === null) {
					throw new RuntimeException("Failed to get tag type for component " . $component->getName());
				}
				if ($component->isProperty()) {
					$properties->setTag($component->getName(), $tag);
					continue;
				}
				$components->setTag($component->getName(), $tag);
			}
			if ($creativeInfo !== null) {
				$properties->setTag("creative_category", NBT::getTagType($creativeInfo->getNumericCategory()));
				$properties->setTag("creative_group", NBT::getTagType($creativeInfo->getGroup()));
			}
			$components->setTag("item_properties", $properties);
			return CompoundTag::create()
				->setTag("components", $components)
				->setInt("id", $itemId)
				->setString("name", $identifier);
		}
		return CompoundTag::create();
	}

	/**
	 * Registers a custom item ID to the required mappings in the global ItemTypeDictionary instance.
	 */
	private function registerCustomItemMapping(string $identifier, int $itemId, ItemTypeEntry $entry): void {
		$this->mappings[] = [$identifier, $itemId, $entry];
		if(!$this->listenerRegistered){
			$this->listenerRegistered = true;
			TypeConverter::addCreationListener(function(TypeConverter $converter): void {
				$dictionary = $converter->getItemTypeDictionary();
				$sorted = $this->sortedMappings ?? count($this->mappings);
				foreach(array_slice($this->mappings, 0, $sorted) as [$identifier, $itemId, $entry]){
					$this->applyItemMapping($dictionary, $identifier, $itemId, $entry);
				}
				if($this->sortedMappings !== null){
					$this->sortItemTypes($dictionary);
				}
				foreach(array_slice($this->mappings, $sorted) as [$identifier, $itemId, $entry]){
					$this->applyItemMapping($dictionary, $identifier, $itemId, $entry);
				}
				if($this->componentTreesDropped){
					self::dropComponentTrees($dictionary);
				}
			});
		}
		foreach(TypeConverter::getAll() as $converter){
			$this->applyItemMapping($converter->getItemTypeDictionary(), $identifier, $itemId, $entry);
		}
	}

	public function registerSharedItems(): void {
		foreach(SharedRegistry::getInstance()->getItemEntries() as $identifier => $entry){
			if(!isset($this->itemTableEntries[$identifier])){
				$this->itemTableEntries[$identifier] = $entry;
				$this->registerCustomItemMapping($identifier, $entry->getNumericId(), $entry);
			}
		}
		$this->sortedMappings = count($this->mappings);
		foreach(TypeConverter::getAll() as $converter){
			$this->sortItemTypes($converter->getItemTypeDictionary());
		}
	}

	private function sortItemTypes(ItemTypeDictionary $dictionary): void {
		$custom = $this->itemTableEntries;
		(function() use ($custom): void {
			$vanilla = [];
			$own = [];
			foreach($this->itemTypes as $entry){
				if(isset($custom[$entry->getStringId()])){
					$own[] = $entry;
				}else{
					$vanilla[] = $entry;
				}
			}
			usort($own, static fn(ItemTypeEntry $a, ItemTypeEntry $b): int => $a->getNumericId() <=> $b->getNumericId());
			$this->itemTypes = [...$vanilla, ...$own];
		})->call($dictionary);
	}

	public function dropComponentNbtTrees(): void {
		$this->componentTreesDropped = true;
		foreach(TypeConverter::getAll() as $converter){
			self::dropComponentTrees($converter->getItemTypeDictionary());
		}
	}

	private static function dropComponentTrees(ItemTypeDictionary $dictionary): void {
		$empty = new CompoundTag();
		foreach($dictionary->getEntries() as $entry){
			$nbt = $entry->getComponentNbt();
			$nbt->getEncodedNbt();
			(function() use ($empty): void {
				$this->nbtRoot = $empty;
			})->call($nbt);
		}
	}

	private function applyItemMapping(ItemTypeDictionary $dictionary, string $identifier, int $itemId, ItemTypeEntry $entry): void {
		(function() use ($identifier, $itemId, $entry): void {
			$this->intToStringIdMap[$itemId] ??= $identifier;
			$this->stringToIntMap[$identifier] ??= $itemId;
			$this->itemTypes[] = $entry;
		})->call($dictionary);
	}

	/**
	 * Registers the required mappings for the block to become an item that can be placed etc. It is assigned an ID that
	 * correlates to its block ID.
	 */
	public function registerBlockItem(string $identifier, Block $block): void {
		$itemId = SharedRegistry::getInstance()->getItemId($identifier, $block->getIdInfo()->getBlockTypeId());
		StringToItemParser::getInstance()->registerBlock($identifier, fn() => clone $block);
		$this->itemTableEntries[$identifier] = $entry = new ItemTypeEntry($identifier, $itemId, false, 2, new CacheableNbt(CompoundTag::create()));
		SharedRegistry::getInstance()->checkItem($entry);
		$this->registerCustomItemMapping($identifier, $itemId, $entry);

		$blockItemIdMap = BlockItemIdMap::getInstance();
		$reflection = new ReflectionClass($blockItemIdMap);

		$itemToBlockId = $reflection->getProperty("itemToBlockId");
		/** @var string[] $value */
		$value = $itemToBlockId->getValue($blockItemIdMap);
		$itemToBlockId->setValue($blockItemIdMap, $value + [$identifier => $identifier]);
	}
}
