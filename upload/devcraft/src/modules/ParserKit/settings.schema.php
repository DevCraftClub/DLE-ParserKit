<?php

declare(strict_types=1);

use DevCraft\Core\Enums\FormLayout;
use DevCraft\Form\FormSchemaBuilder;

/**
 * Глобальные настройки ParserKit.
 */

$osOptions = [
	'Windows' => 'Windows',
	'Linux'   => 'Linux',
	'macOS'   => 'macOS',
	'iOS'     => 'iOS',
	'Android' => 'Android',
];

$browserOptions = [
	'Chrome'  => 'Chrome',
	'Firefox' => 'Firefox',
	'Safari'  => 'Safari',
	'Edge'    => 'Edge',
	'Opera'   => 'Opera',
];

$deviceOptions = [
	'desktop' => 'desktop',
	'mobile'  => 'mobile',
	'tablet'  => 'tablet',
];

$apilayerOs = [
	'windows' => 'Windows',
	'linux'   => 'Linux',
	'mac'     => 'Mac',
	'android' => 'Android',
];

$apilayerBrowsers = [
	'chrome'  => 'Chrome',
	'firefox' => 'Firefox',
	'ie'      => 'Internet Explorer',
];

return FormSchemaBuilder::create('parserkit')
	->layout(FormLayout::TABS)
	->section(__('Опрос донора'))
		->number('probe_timeout_sec', __('Таймаут опроса (сек)'))
			->default(30)
		->number('probe_max_bytes', __('Макс. размер ответа (байт)'))
			->default(2097152)
		->number('probe_max_items', __('Макс. записей списка'))
			->default(100)
	->section(__('Капча'))
		->text('captcha_2captcha_key', __('Ключ 2captcha'))
			->description(__('Для автоматического решения reCAPTCHA v2 и Cloudflare Turnstile. Без ключа при капче откроется окно для ручного токена.'))
			->metro(['type' => 'password', 'autocomplete' => 'new-password'])
			->default('')
		->number('captcha_antispam_sec', __('Пауза перед решением (сек)'))
			->description(__('Антиспам-таймаут перед обращением к сервису капчи.'))
			->default(5)
	->section(__('User-Agent'))
		->text('http_user_agent', __('User-Agent по умолчанию'))
			->description(__('Фиксированная строка для режима «свой» с пустым полем и как запасной вариант. При включённом флаге ниже дописывается в конец строк, полученных от API.'))
			->default('DLE-ParserKit/210.1.1')
		->checkbox('ua_autogen_include_default', __('Дописывать UA по умолчанию при автогенерации'))
			->description(__('Если включено: после ответа API к строке добавляется « {User-Agent по умолчанию}». Действует для пула, обновления по крону и режима «свежий» у донора.'))
			->default(false)
		->select('ua_provider', __('Сервис генерации'))
			->description(__('Генерировать — через API; разбирать готовую строку — на сайте, без API. Локальный режим только для разбора и ручного ввода.'))
			->options([
				'api_ninjas' => 'API Ninjas',
				'apilayer'   => 'APILayer',
				'local'      => __('Локально (только разбор)'),
			])
			->default('api_ninjas')
		->text('ua_api_key_ninjas', __('Ключ API Ninjas'))
			->description(__('Заголовок X-Api-Key. Нужен для генерации, ротации пула и режима «свежий» у донора.'))
			->metro(['type' => 'password', 'autocomplete' => 'new-password'])
			->default('')
		->text('ua_api_key_apilayer', __('Ключ APILayer'))
			->description(__('Заголовок apikey. Оба ключа сохраняются при смене сервиса.'))
			->metro(['type' => 'password', 'autocomplete' => 'new-password'])
			->default('')
		->multi('ua_ninjas_os', __('Ninjas: ОС'))
			->description(__('Необязательно. При генерации берётся одно случайное значение.'))
			->options($osOptions)
			->default([])
		->multi('ua_ninjas_browser', __('Ninjas: браузер'))
			->description(__('Необязательно. При генерации берётся одно случайное значение.'))
			->options($browserOptions)
			->default([])
		->text('ua_ninjas_brand', __('Ninjas: бренд'))
			->default('')
		->text('ua_ninjas_model', __('Ninjas: модель'))
			->default('')
		->multi('ua_apilayer_devices', __('APILayer: устройства'))
			->options($deviceOptions)
			->default([])
		->multi('ua_apilayer_os', __('APILayer: ОС'))
			->options($apilayerOs)
			->default([])
		->multi('ua_apilayer_browsers', __('APILayer: браузеры'))
			->options($apilayerBrowsers)
			->default([])
		->number('ua_pool_size', __('Размер пула User-Agent'))
			->description(__('Сколько строк держать в пуле после ротации или пополнения.'))
			->default(50)
		->checkbox('ua_rotate_enabled', __('Включить ротацию по крону'))
			->description(__('Без включения ни авто-cron DLE, ни внешний URL крона не меняют пул.'))
			->default(false)
		->select('ua_rotate_mode', __('Режим ротации пула'))
			->options([
				'topup'  => __('Добить до размера (старые оставить)'),
				'refill' => __('Очистить и набрать заново'),
			])
			->default('topup')
		->select('ua_dle_cron', __('Авто-cron DLE'))
			->description(__('Когда вызывать обновление пула из штатного cron.php сайта. «Выкл» — только внешний URL (если задан секрет).'))
			->options([
				'off' => __('Выкл'),
				'1'   => __('Уровень 1 (~каждые 2 часа)'),
				'2'   => __('Уровень 2 (раз в сутки)'),
			])
			->default('off')
		->number('ua_rotate_batch', __('Лимит вызовов API за один прогон'))
			->description(__('И для крона, и для «Сгенерировать N» на странице пула (верхняя граница N).'))
			->default(20)
		->text('ua_cron_token', __('Секрет URL крона'))
			->description(__('Пустой — внешний вызов не принимают. Передавайте в теле POST (token) или заголовке X-ParserKit-Cron, не в адресе. Готовый URL — на странице User-Agents.'))
			->default('')
	->build();
