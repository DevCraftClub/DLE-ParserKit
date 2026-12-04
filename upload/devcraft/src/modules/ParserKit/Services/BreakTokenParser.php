<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use Twig\Node\Node;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;

/**
 * Разбор тега {% break %} в песочнице шаблона.
 */
final class BreakTokenParser extends AbstractTokenParser {

	/**
	 * Разбор токена Twig.
	 *
	 * @param   Token  $token  Параметр метода.
	 *
	 * @return Node Узел Twig (возможно изменённый).
	 */
	public function parse(Token $token): Node {
		$this->parser->getStream()->expect(Token::BLOCK_END_TYPE);

		return new BreakNode($token->getLine());
	}

	/**
	 * Имя тега Twig.
	 *
	 * @return string Строковый результат.
	 */
	public function getTag(): string {
		return 'break';
	}

}
