<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Support\DleDataService;
use DLEPlugins;
use Throwable;

/**
 * Скачивает http(s) из доп. полей типа файл и сохраняет через UploadService.
 */
final class RemoteFileIngest {

	private const FILE_TYPES = ['image', 'imagegalery', 'file', 'video', 'audio'];

	/**
	 * @param   array<string, mixed>  $xfields
	 */
	public static function isRemoteFileValue(string $target, string $value, array $xfields): bool {
		if(!str_starts_with($target, 'xfields.')) {
			return false;
		}

		$meta = $xfields[substr($target, 8)] ?? NULL;

		if(!is_array($meta)) {
			return false;
		}

		$type = (string) ($meta['type'] ?? $meta['typefield'] ?? '');

		if(!in_array($type, self::FILE_TYPES, true)) {
			return false;
		}

		foreach(self::parts($type, $value) as $part) {
			if(self::addressKind($part) === 'http') {
				return true;
			}
		}

		return false;
	}

	/**
	 * Один запрос на поле: галерея — несколько адресов, в ответ одна строка путей.
	 *
	 * @param   array<string, mixed>  $options
	 *
	 * @return array{ok:bool,value:string,error:string}
	 */
	public function storeField(string $target, string $value, array $options): array {
		try {
			$xfields = DleDataService::postXfields();
		} catch(Throwable) {
			$xfields = [];
		}

		if(!is_array($xfields)) {
			$xfields = [];
		}

		$name = str_starts_with($target, 'xfields.')? substr($target, 8) : $target;
		$meta = $xfields[$name] ?? NULL;
		$type = is_array($meta)? (string) ($meta['type'] ?? $meta['typefield'] ?? '') : '';

		if(!in_array($type, self::FILE_TYPES, true)) {
			return ['ok' => false, 'value' => '', 'error' => __('Поле не принимает файл')];
		}

		$limit = $this->byteLimit(is_array($meta)? $meta : [], $type, (int) ($options['max_bytes'] ?? 2097152));
		$out = [];

		foreach(self::parts($type, $value) as $part) {
			if($part === '') {
				continue;
			}

			$kind = self::addressKind($part);

			if($kind === 'local') {
				$out[] = $part;
				continue;
			}

			if($kind !== 'http') {
				return ['ok' => false, 'value' => '', 'error' => __('Адрес «') . $part . __('» оставлен: нужен http(s)')];
			}

			try {
				$fetch = $options;
				$fetch['max_bytes'] = $limit;
				$body = $this->probe->fetchBody($part, $fetch);
				$out[] = $this->storeBody($body, $part, $type);
			} catch(Throwable $e) {
				return ['ok' => false, 'value' => '', 'error' => __('Файл не сохранён, адрес оставлен: ') . $part . ' — ' . $e->getMessage()];
			}
		}

		if($out === []) {
			return ['ok' => false, 'value' => '', 'error' => __('Нечего сохранять')];
		}

		return ['ok' => true, 'value' => implode(',', $out), 'error' => ''];
	}

	public function __construct(
		private readonly ProbeService $probe = new ProbeService(),
	) {}

	/**
	 * @param   array<string, mixed>  $meta
	 */
	private function byteLimit(array $meta, string $type, int $moduleMax): int {
		$raw = in_array($type, ['image', 'imagegalery'], true)
			? ($meta['image_max_size'] ?? '')
			: ($meta['file_max_size'] ?? '');

		if($raw === '' || $raw === NULL) {
			$raw = $meta['max_size'] ?? '';
		}

		$kb = (int) $raw;

		if($kb < 1) {
			return max(1024, $moduleMax);
		}

		return $kb * 1024;
	}

	/**
	 * @return list<string>
	 */
	private static function parts(string $type, string $value): array {
		if($type === 'imagegalery') {
			return array_map(trim(...), explode(',', $value));
		}

		return [trim($value)];
	}

	private static function addressKind(string $value): string {
		if($value === '') {
			return 'empty';
		}

		$scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));

		if($scheme === 'http' || $scheme === 'https') {
			return 'http';
		}

		return $scheme !== '' ? 'bad' : 'local';
	}

	private function storeBody(string $body, string $url, string $type): string {
		$name = basename((string) parse_url($url, PHP_URL_PATH));

		if($name === '' || $name === '.' || $name === '/') {
			$name = 'file.bin';
		}

		$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

		if(in_array($ext, ['php', 'phtml', 'phar', 'pht', 'php3', 'php4', 'php5', 'php7', 'php8'], true)) {
			throw new \RuntimeException(__('Такое расширение файла не сохраняется'));
		}

		$tmp = tempnam(sys_get_temp_dir(), 'pkf');

		if($tmp === false) {
			throw new \RuntimeException(__('Не удалось подготовить временный файл'));
		}

		file_put_contents($tmp, $body);
		$subdir = in_array($type, ['image', 'imagegalery'], true) ? 'posts' : 'public_files';

		if(!class_exists(\DleApi\Http\V2\Upload\UploadService::class, false)) {
			require_once DLEPlugins::Check(ROOT_DIR . '/api/src/Http/V2/Upload/UploadService.php');
		}

		$stored = (new \DleApi\Http\V2\Upload\UploadService())->store([
			'tmp_name' => $tmp,
			'name'     => $name,
			'error'    => UPLOAD_ERR_OK,
			'size'     => strlen($body),
			'type'     => '',
		], $subdir);
		$path   = (string) ($stored['path'] ?? '');

		if($path === '') {
			throw new \RuntimeException(__('Сервис загрузки не вернул путь'));
		}

		return $path;
	}

}
