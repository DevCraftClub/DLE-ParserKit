<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DLEPlugins;
use Throwable;

/**
 * Скачивает http(s) из доп. полей типа файл и сохраняет через UploadService.
 */
final class RemoteFileIngest {

	private const FILE_TYPES = ['image', 'imagegalery', 'file', 'video', 'audio'];

	/** Верхний предел адресов (URL или локальных путей) в одном файловом поле за запрос. */
	private const int MAX_FILE_URLS = 20;

	/** Общий бюджет времени на все загрузки одного поля (сек). */
	private const int MAX_TOTAL_SECONDS = 60;

	/**
	 * Белый список расширение → MIME по типу доп. поля.
	 *
	 * @var array<string, array<string, string>>
	 */
	private const array ALLOWED = [
		'image'       => [
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
		],
		'imagegalery' => [
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
		],
		'video'       => [
			'mp4'  => 'video/mp4',
			'webm' => 'video/webm',
		],
		'audio'       => [
			'mp3' => 'audio/mpeg',
			'ogg' => 'audio/ogg',
			'm4a' => 'audio/mp4',
		],
		'file'        => [
			'pdf' => 'application/pdf',
			'zip' => 'application/zip',
			'txt' => 'text/plain',
		],
	];

	/**
	 * Проверяет, нужно ли скачивать значение как удалённый файл доп. поля.
	 *
	 * @param   string  $target   Строковое значение.
	 * @param   string  $value    Значение для преобразования.
	 * @param   array   $xfields  Ассоциативный массив или список.
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	public static function isRemoteFileValue(string $target, string $value, array $xfields): bool {
		if (!str_starts_with($target, 'xfields.')) {
			return FALSE;
		}

		$meta = $xfields[substr($target, 8)] ?? NULL;

		if (!is_array($meta)) {
			return FALSE;
		}

		$type = (string) ($meta['type'] ?? $meta['typefield'] ?? '');

		if (!in_array($type, self::FILE_TYPES, TRUE)) {
			return FALSE;
		}

		foreach (self::parts($type, $value) as $part) {
			if (self::addressKind($part) === 'http') {
				return TRUE;
			}
		}

		return FALSE;
	}

	/**
	 * Один запрос на поле: галерея — несколько адресов, в ответ одна строка путей.
	 *
	 * @param   array<string, mixed>  $options
	 *
	 * @return array{ok:bool,value:string,error:string}
	 */
	public function storeField(string $target, string $value, array $options): array {
		$xfields = FieldMapper::postXfieldsOnce();
		$name    = str_starts_with($target, 'xfields.') ? substr($target, 8) : $target;
		$meta = $xfields[$name] ?? NULL;
		$type = is_array($meta) ? (string) ($meta['type'] ?? $meta['typefield'] ?? '') : '';

		if (!in_array($type, self::FILE_TYPES, TRUE)) {
			return ['ok' => FALSE, 'value' => '', 'error' => __('Поле не принимает файл')];
		}

		$limit    = $this->byteLimit(is_array($meta) ? $meta : [], $type, (int) ($options['max_bytes'] ?? 2097152));
		$out      = [];
		$errors   = [];
		$parts    = self::parts($type, $value);
		$deadline = hrtime(TRUE) + self::MAX_TOTAL_SECONDS * 1_000_000_000;

		if (count($parts) > self::MAX_FILE_URLS) {
			return [
				'ok'    => FALSE,
				'value' => '',
				'error' => __('Слишком много адресов в поле (максимум ') . self::MAX_FILE_URLS . ')',
			];
		}

		foreach ($parts as $part) {
			if ($part === '') {
				continue;
			}

			if (hrtime(TRUE) > $deadline) {
				$errors[] = __('Лимит времени: остальные файлы пропущены');
				break;
			}

			$kind = self::addressKind($part);

			if ($kind === 'local') {
				$safe = self::normalizeLocalUploadPath($part);

				if ($safe === NULL) {
					$errors[] = __('Локальный путь к файлу недопустим');
					continue;
				}

				$out[] = $safe;
				continue;
			}

			if ($kind !== 'http') {
				$errors[] = __('Адрес оставлен: нужен http(s)');
				continue;
			}

			try {
				$fetch                 = $options;
				$fetch['max_bytes']    = $limit;
				$fetch['timeout_sec']  = min((int) ($fetch['timeout_sec'] ?? 30), 15);
				$body                  = $this->probe->fetchBody($part, $fetch);
				$out[]                 = $this->storeBody($body, $part, $type);
			} catch (Throwable $e) {
				$safe     = $this->probe->publicError($e);
				$errors[] = __('Файл не сохранён') . ($safe !== '' ? ': ' . $safe : '');
			}
		}

		if ($out === []) {
			return [
				'ok'    => FALSE,
				'value' => '',
				'error' => $errors !== [] ? implode('; ', $errors) : __('Нечего сохранять'),
			];
		}

		return [
			'ok'    => TRUE,
			'value' => implode(',', $out),
			'error' => $errors !== [] ? implode('; ', $errors) : '',
		];
	}

	/**
	 * Создаёт экземпляр класса.
	 *
	 * @param   ProbeService  $probe  Результат опроса.
	 */
	public function __construct(
		private readonly ProbeService $probe = new ProbeService(),
	) {}

	/**
	 * Верхний предел размера тела ответа.
	 *
	 * @param   array   $meta  Метаданные поля.
	 * @param   string  $type  Тип.
	 * @param   int     $moduleMax
	 *
	 * @return int
	 */
	private function byteLimit(array $meta, string $type, int $moduleMax): int {
		$raw = in_array($type, ['image', 'imagegalery'], TRUE)
			? ($meta['image_max_size'] ?? '')
			: ($meta['file_max_size'] ?? '');

		if ($raw === '' || $raw === NULL) {
			$raw = $meta['max_size'] ?? '';
		}

		$kb = (int) $raw;

		if ($kb < 1) {
			return max(1024, $moduleMax);
		}

		return $kb * 1024;
	}

	/**
	 * Части составного значения файлового поля.
	 *
	 * @param   string  $type  Тип.
	 * @param   string  $value  Значение атрибута value.
	 *
	 * @return array
	 */
	private static function parts(string $type, string $value): array {
		// Несколько URL после {% split %} — через запятую для image/file/галереи.
		if (in_array($type, ['imagegalery', 'image', 'file', 'video', 'audio'], TRUE)) {
			return array_values(array_filter(array_map(trim(...), explode(',', $value)), static fn (string $p): bool => $p !== ''));
		}

		return [trim($value)];
	}

	/**
	 * Классифицирует адрес: URL, IPv4, IPv6 или неизвестный.
	 *
	 * @param   string  $value  Значение для преобразования.
	 *
	 * @return string Строковый результат.
	 */
	private static function addressKind(string $value): string {
		if ($value === '') {
			return 'empty';
		}

		$scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));

		if ($scheme === 'http' || $scheme === 'https') {
			return 'http';
		}

		return $scheme !== '' ? 'bad' : 'local';
	}

	/**
	 * Только относительный путь в uploads без «..».
	 *
	 * @param   string  $path  Путь в данных.
	 *
	 * @return ?string Значение типа string или null.
	 */
	private static function normalizeLocalUploadPath(string $path): ?string {
		$path = str_replace('\\', '/', trim($path));

		if ($path === '' || str_contains($path, '://') || str_contains($path, "\0")) {
			return NULL;
		}

		$path = ltrim($path, '/');

		if (str_contains($path, '..')) {
			return NULL;
		}

		if (!str_starts_with($path, 'uploads/') && !str_starts_with($path, 'upload/')) {
			return NULL;
		}

		return $path;
	}

	/**
	 * Сохраняет тело ответа в кэш.
	 *
	 * @param   string  $body  Тело ответа или запроса.
	 * @param   string  $url   URL для проверки или запроса.
	 * @param   string  $type  Тип значения или поля.
	 *
	 * @return string Строковый результат.
	 */
	private function storeBody(string $body, string $url, string $type): string {
		$map  = self::ALLOWED[$type] ?? [];
		$mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body) ?: '';
		$ext  = array_search($mime, $map, TRUE);

		if (!is_string($ext) || $ext === '') {
			throw new \RuntimeException(__('Тип файла не разрешён'));
		}

		$name = bin2hex(random_bytes(8)) . '.' . $ext;
		$tmp  = tempnam(sys_get_temp_dir(), 'pkf');

		if ($tmp === FALSE) {
			throw new \RuntimeException(__('Не удалось подготовить временный файл'));
		}

		try {
			file_put_contents($tmp, $body, LOCK_EX);
			$subdir = in_array($type, ['image', 'imagegalery'], TRUE) ? 'posts' : 'public_files';

			$uploadPath = ROOT_DIR . '/api/src/Http/V2/Upload/UploadService.php';

			if (!class_exists(\DleApi\Http\V2\Upload\UploadService::class, FALSE)) {
				if (!is_file($uploadPath)) {
					throw new \RuntimeException(__('Нужен DleApi UploadService для сохранения файлов'));
				}

				require_once DLEPlugins::Check($uploadPath);
			}

			$stored = (new \DleApi\Http\V2\Upload\UploadService())->store([
				'tmp_name' => $tmp,
				'name'     => $name,
				'error'    => UPLOAD_ERR_OK,
				'size'     => strlen($body),
				'type'     => $mime,
			], $subdir);
			$path = (string) ($stored['path'] ?? '');

			if ($path === '') {
				throw new \RuntimeException(__('Сервис загрузки не вернул путь'));
			}

			return $path;
		} finally {
			if (is_file($tmp)) {
				@unlink($tmp);
			}
		}
	}

}
