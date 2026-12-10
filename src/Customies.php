<?php
declare(strict_types=1);

namespace customiesdevs\customies;

use customiesdevs\customies\block\BlockPalette;
use customiesdevs\customies\block\CustomiesBlockFactory;
use customiesdevs\customies\item\CustomiesItemFactory;
use GlobalLogger;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use function count;

final class Customies {

	/**
	 * Initialize Customies as a library within a host plugin.
	 * Call this from your plugin's onEnable() AFTER registering all custom blocks/items.
	 */
	public static function init(PluginBase $plugin, ?string $hostBlocksFile = null): void {
		$plugin->getServer()->getPluginManager()->registerEvents(new CustomiesListener(), $plugin);
		if($hostBlocksFile !== null){
			$registry = SharedRegistry::getInstance();
			$registry->loadHostBlocks($hostBlocksFile);
			GlobalLogger::get()->info("[Customies] numbering blocks around " . count($registry->getHostBlocks()) . " host blocks (" . $registry->getHostHash() . ")");
		}
		CustomiesBlockFactory::getInstance()->registerSharedBlocks();
		CustomiesItemFactory::getInstance()->registerSharedItems();
		SharedRegistry::getInstance()->save();

		$cachePath = $plugin->getDataFolder() . "customies_idcache";
		$plugin->getScheduler()->scheduleDelayedTask(new ClosureTask(static function () use ($cachePath, $hostBlocksFile): void {
			BlockPalette::getInstance()->sortStates();
			CustomiesItemFactory::getInstance()->dropComponentNbtTrees();
			CustomiesBlockFactory::getInstance()->addWorkerInitHook($cachePath, $hostBlocksFile);
		}), 0);
	}
}
