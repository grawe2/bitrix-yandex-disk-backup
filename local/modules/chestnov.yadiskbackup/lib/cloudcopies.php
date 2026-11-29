<?php
declare(strict_types=1);

namespace Chestnov\YaDiskBackup;

final class CloudCopies
{
    private const FOLDER = '/^\d{4}-\d\d-\d\d_\d\d-\d\d-\d\d(?:_[0-9a-f]{16})?$/D';

    public function __construct(private readonly Disk $disk, private readonly string $root) {}

    public static function validFolder(string $folder): bool
    {
        return preg_match(self::FOLDER, $folder) === 1;
    }

    private function complete(array $item): bool
    {
        $properties = $item['custom_properties'] ?? [];
        return ($item['type'] ?? '') === 'dir' && ($properties['chestnov_complete'] ?? '') === 'Y'
            && preg_match('/^[a-f0-9]{32}$/D', $properties['chestnov_owner'] ?? '')
            && preg_match('/^[a-f0-9]{64}$/D', $properties['chestnov_backup'] ?? '');
    }

    public function copies(): array
    {
        return array_keys($this->folderIds());
    }

    public function folderIds(): array
    {
        $folders = [];
        if ($this->disk->info($this->root)) {
            foreach ($this->disk->children($this->root) as $item) {
                if ($this->complete($item) && self::validFolder($item['name'])) {
                    $folders[$item['name']] = $item['resource_id'] ?? '';
                }
            }
        }
        krsort($folders, SORT_STRING);
        return $folders;
    }

    public function moveToTrash(string $folder, string $expectedId): void
    {
        if ($expectedId === '' || !self::validFolder($folder)) {
            throw new \RuntimeException('Обновите список и выберите копию для удаления.');
        }
        $pending = Download::pending();
        if ($pending && $pending['root'] === $this->root && $pending['folder'] === $folder) {
            throw new \RuntimeException('Для этой копии начато скачивание. Завершите или отмените его перед удалением.');
        }
        $path = $this->root . '/' . $folder;
        $info = $this->disk->info($path);
        if (!$this->complete($info) || ($info['resource_id'] ?? '') !== $expectedId) {
            throw new \RuntimeException('Копия изменилась или уже удалена. Обновите список.');
        }
        $this->disk->remove($path);
    }

    public function manifest(string $folder): array
    {
        $info = self::validFolder($folder) ? $this->disk->info($this->root . '/' . $folder) : [];
        if (!$this->complete($info)) {
            throw new \UnexpectedValueException('Готовая копия не найдена в выбранной папке.');
        }
        $parts = [];
        $base = null;
        foreach ($this->disk->children($this->root . '/' . $folder) as $file) {
            $name = $file['name'];
            if ($file['type'] !== 'file' || !preg_match('~^([^/\\\\:\x00-\x1f]+?\.(?:tar|enc)(?:\.gz)?)(?:\.([1-9]\d*))?$~iD', $name, $m)
                || ($base !== null && $m[1] !== $base) || ($file['size'] ?? 0) <= 0
                || !preg_match('/^[a-f0-9]{64}$/Di', $file['sha256'] ?? '')) {
                throw new \UnexpectedValueException('Проверьте содержимое папки. Требуется один комплект архива с размерами и SHA-256 всех томов.');
            }
            $base = $m[1];
            $parts[(int)($m[2] ?? 0)] = ['name' => $name, 'size' => $file['size'], 'hash' => strtolower($file['sha256'])];
        }
        ksort($parts, SORT_NUMERIC);
        $expected = $info['custom_properties']['chestnov_parts'] ?? count($parts);
        if (!$parts || (int)$expected !== count($parts) || array_keys($parts) !== range(0, count($parts) - 1)) {
            throw new \UnexpectedValueException('Нарушена последовательность томов резервной копии.');
        }
        $content = $info['custom_properties']['chestnov_content'] ?? null;
        if ($content !== null && $content !== hash('sha256', implode('', array_column($parts, 'hash')))) {
            throw new \UnexpectedValueException('Содержимое копии изменилось после выгрузки.');
        }
        return $parts;
    }
}
