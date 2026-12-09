<?php

declare(strict_types=1);

use DevCraft\Types\AdminLink;
use DevCraft\Types\ModuleManifest;
use DevCraft\Builders\ComposerTypeBuilder;
use DevCraft\Builders\ModuleAssetsBuilder;
use DevCraft\Builders\ModuleAjaxConfigBuilder;
use DevCraft\Builders\ModuleManifestBuilder;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Pages\DashboardPage;
use DevCraft\Modules\ParserKit\Pages\DonorsPage;
use DevCraft\Modules\ParserKit\Pages\EditDonorPage;
use DevCraft\Modules\ParserKit\Pages\TemplatesPage;
use DevCraft\Modules\ParserKit\Pages\EditTemplatePage;
use DevCraft\Modules\ParserKit\Pages\SettingsPage;
use DevCraft\Modules\ParserKit\Pages\UserAgentsPage;
use DevCraft\Modules\ParserKit\Pages\ProxiesPage;
use DevCraft\Modules\ParserKit\Pages\ChangelogPage;
use DevCraft\Modules\ParserKit\Ajax\DonorHandler;
use DevCraft\Modules\ParserKit\Ajax\ProbeHandler;
use DevCraft\Modules\ParserKit\Ajax\TemplateHandler;
use DevCraft\Modules\ParserKit\Ajax\SettingsHandler;
use DevCraft\Modules\ParserKit\Ajax\FillHandler;
use DevCraft\Modules\ParserKit\Ajax\UserAgentsHandler;
use DevCraft\Modules\ParserKit\Ajax\ProxiesHandler;

/**
 * Манифест модуля ParserKit.
 *
 * @return ModuleManifest
 */
return ModuleManifestBuilder::create()
	->mod(ParserKitIdentity::mod())
	->code(ParserKitIdentity::code())
	->name('ParserKit')
	->version('210.2.0')
	->description(__('Универсальный парсер новостей на донорах'))
	->icon('mif-search')
	->docsLink('https://readme.devcraft.club/dev/dle/parserkit/getting_started')
	->menu([
		AdminLink::page(__('Главная'), 'dashboard', DashboardPage::class, 'mif-home', ParserKitIdentity::mod()),
		AdminLink::page(__('Доноры'), 'donors', DonorsPage::class, 'mif-feed', ParserKitIdentity::mod()),
		AdminLink::hidden('edit_donor', EditDonorPage::class),
		AdminLink::page(__('User-Agents'), 'user_agents', UserAgentsPage::class, 'mif-laptop', ParserKitIdentity::mod()),
		AdminLink::page(__('Прокси'), 'proxies', ProxiesPage::class, 'mif-earth', ParserKitIdentity::mod()),
		AdminLink::page(__('Шаблоны'), 'templates', TemplatesPage::class, 'mif-files-empty', ParserKitIdentity::mod()),
		AdminLink::hidden('edit_template', EditTemplatePage::class),
		AdminLink::page(__('Настройки'), 'settings', SettingsPage::class, 'mif-cog', ParserKitIdentity::mod()),
		AdminLink::page(__('Журнал изменений'), 'changelog', ChangelogPage::class, 'mif-library', ParserKitIdentity::mod()),
	])
	->ajax(
		ModuleAjaxConfigBuilder::create('admin')
			->methods([
				'donor_save'         => DonorHandler::class,
				'donor_probe_draft'  => DonorHandler::class,
				'donor_probe_commit' => DonorHandler::class,
				'donor_delete'       => DonorHandler::class,
				'donor_toggle'       => DonorHandler::class,
				'donor_export'        => DonorHandler::class,
				'donor_import'        => DonorHandler::class,
				'donor_parse_cookies' => DonorHandler::class,
				'donor_probe'        => ProbeHandler::class,
				'template_save'         => TemplateHandler::class,
				'template_preview_expr' => TemplateHandler::class,
				'template_delete'       => TemplateHandler::class,
				'template_toggle'       => TemplateHandler::class,
				'template_copy'         => TemplateHandler::class,
				'template_export'       => TemplateHandler::class,
				'template_import'       => TemplateHandler::class,
				'settings_save'    => SettingsHandler::class,
				'fill_donors'      => FillHandler::class,
				'fill_templates'   => FillHandler::class,
				'fill_list'        => FillHandler::class,
				'fill_fetch'       => FillHandler::class,
				'fill_apply'       => FillHandler::class,
				'fill_store_file'  => FillHandler::class,
				'ua_list'          => UserAgentsHandler::class,
				'ua_generate'      => UserAgentsHandler::class,
				'ua_parse'         => UserAgentsHandler::class,
				'ua_add'           => UserAgentsHandler::class,
				'ua_save'          => UserAgentsHandler::class,
				'ua_delete'        => UserAgentsHandler::class,
				'ua_rotate_now'    => UserAgentsHandler::class,
				'ua_rotate'        => UserAgentsHandler::class,
				'proxy_list'       => ProxiesHandler::class,
				'proxy_add'        => ProxiesHandler::class,
				'proxy_save'       => ProxiesHandler::class,
				'proxy_delete'     => ProxiesHandler::class,
			])
			->publicMethod('fill_donors', FillHandler::class)
			->publicMethod('fill_templates', FillHandler::class)
			->publicMethod('fill_list', FillHandler::class)
			->publicMethod('fill_fetch', FillHandler::class)
			->publicMethod('fill_apply', FillHandler::class)
			->publicMethod('fill_store_file', FillHandler::class)
			->publicMethod('ua_rotate', UserAgentsHandler::class, true)
	)
	->composerRequired([
		ComposerTypeBuilder::create('donatj/phpuseragentparser')->minVersion('^1.10')->hardRequired()->build(),
		ComposerTypeBuilder::create('2captcha/2captcha')->minVersion('^1.0')->hardRequired()->build(),
	])
	->assets(ModuleAssetsBuilder::create()
		->js([
			'parserkit.chain.js',
			'parserkit.js',
		])
		->css([
			'parserkit.css',
		])
	)
	->changelog(require DLEPlugins::Check(DEVCRAFT_MODULES . '/ParserKit/changelog.data.php'))
	->build(__DIR__);
