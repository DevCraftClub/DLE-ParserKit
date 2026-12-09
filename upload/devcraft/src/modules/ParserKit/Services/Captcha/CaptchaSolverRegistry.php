<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Captcha;

use RuntimeException;

/**
 * Реестр решателей капчи (ядро + якорь для Extended).
 */
final class CaptchaSolverRegistry {

	/** @var list<CaptchaSolverInterface> */
	private array $solvers = [];

	public function __construct() {
		$this->solvers[] = new TwoCaptchaSolver();

		// DevCraft ParserKitExtended: start
		// якорь: зарегистрировать доп. CaptchaSolverInterface (hCaptcha, FunCaptcha, …)
		// DevCraft ParserKitExtended: end
	}

	/**
	 * Решает капчу подходящим обработчиком.
	 *
	 * @throws RuntimeException
	 */
	public function solve(CaptchaChallenge $challenge, array $config): string {
		foreach ($this->solvers as $solver) {
			if ($solver->supports($challenge->type)) {
				return $solver->solve($challenge, $config);
			}
		}

		throw new RuntimeException(
			'Тип капчи «' . $challenge->type . '» не поддерживается. Установите ParserKit: Extended или решите вручную.',
		);
	}

	/**
	 * Добавляет решатель (для патчей Extended).
	 */
	public function register(CaptchaSolverInterface $solver): void {
		$this->solvers[] = $solver;
	}

}
