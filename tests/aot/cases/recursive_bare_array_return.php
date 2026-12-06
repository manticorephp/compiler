<?php
// a recursive `: array` method (FileBag::fixPhpFilesArray) whose returned array its own results fill
class FileBag {
    private const FILE_KEYS = ['error', 'full_path', 'name', 'size', 'tmp_name', 'type'];
    public function convert(mixed $file): mixed { return \is_array($file) ? $this->fixPhpFilesArray($file) : $file; }
    protected function fixPhpFilesArray(array $data): array
    {
        $keys = array_keys($data + ['full_path' => null]);
        sort($keys);
        if (self::FILE_KEYS !== $keys || !isset($data['name']) || !\is_array($data['name'])) {
            return $data;
        }
        $files = $data;
        foreach (self::FILE_KEYS as $k) {
            unset($files[$k]);
        }
        foreach ($data['name'] as $key => $name) {
            $files[$key] = $this->fixPhpFilesArray([
                'error' => $data['error'][$key],
                'name' => $name,
                'type' => $data['type'][$key],
                'tmp_name' => $data['tmp_name'][$key],
                'size' => $data['size'][$key],
            ] + (isset($data['full_path'][$key]) ? [
                'full_path' => $data['full_path'][$key],
            ] : []));
        }
        return $files;
    }
}
$b = new FileBag();
echo json_encode($b->convert(['name' => ['a' => 'x.txt', 'b' => 'y.txt'], 'type' => ['a' => 't', 'b' => 'u'], 'tmp_name' => ['a' => '/t1', 'b' => '/t2'], 'error' => ['a' => 0, 'b' => 1], 'size' => ['a' => 3, 'b' => 4]])), "\n";
echo json_encode($b->convert(['name' => 'z', 'type' => 't', 'tmp_name' => '/t', 'error' => 0, 'size' => 1])), "\n";
