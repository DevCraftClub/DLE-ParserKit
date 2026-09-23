<?php

declare(strict_types=1);

use DevCraft\Core\Enums\FormLayout;
use DevCraft\Form\FormSchemaBuilder;

/**
 * Глобальные настройки ParserKit.
 */
return FormSchemaBuilder::create('parserkit')
	->layout(FormLayout::TABS)
	->section(__('Опрос донора'))
		->number('probe_timeout_sec', __('Таймаут опроса (сек)'))
			->default(30)
		->number('probe_max_bytes', __('Макс. размер ответа (байт)'))
			->default(2097152)
		->number('probe_max_items', __('Макс. записей списка'))
			->default(100)
		->text('http_user_agent', __('User-Agent HTTP'))
			->default('DLE-ParserKit/210.1.0')
	->build();
