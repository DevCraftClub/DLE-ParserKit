<?php

declare(strict_types=1);

use DLEPlugins;
use DevCraft\Types\AdminLink;
use DevCraft\Types\ModuleManifest;
use DevCraft\Builders\ModuleManifestBuilder;
use DevCraft\Modules\ParserKit\ParserKitIdentity;

/**
 * Манифест модуля ParserKit (каркас без страниц парсера).
 *
 * @return ModuleManifest
 */
return ModuleManifestBuilder::create()
	->mod(ParserKitIdentity::mod())
	->code(ParserKitIdentity::code())
	->name('ParserKit')
	->version('200.0.0')
	->description(__('Универсальный парсер новостей на донорах'))
	->icon('mif-search')
	->menu([
		AdminLink::page(
			__('Главная'),
			'dashboard',
			\DevCraft\Modules\ParserKit\Pages\DashboardPage::class,
			'mif-home',
			ParserKitIdentity::mod()
		),
	])
	->changelog(require DLEPlugins::Check(DEVCRAFT_MODULES . '/ParserKit/changelog.data.php'))
	->build(__DIR__);
