<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit;

use DevCraft\Core\Abstracts\AbstractModuleIdentity;

/**
 * Identity модуля ParserKit.
 *
 * MODULE/CODE = DLE mod (`?mod=parserkit`).
 * Каталог модуля: `devcraft/src/modules/ParserKit/` (`runAdmin(moduleDir: 'ParserKit')`).
 */
final class ParserKitIdentity extends AbstractModuleIdentity {

	public const string MODULE = 'parserkit';

	public const string CODE = 'parserkit';

}
