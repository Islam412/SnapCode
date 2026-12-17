<?php

namespace App\Services;

use RuntimeException;

class EnvFileWriter
{
    public function __construct(private readonly string $path) {}

    /**
     * Update one or more keys in the .env file in a single write.
     *
     * @param  array<string, string|null>  $values
     */
    public function set(array $values): void
    {
        if (! is_file($this->path)) {
            throw new RuntimeException('Environment file not found: '.$this->path);
        }

        $contents = file_get_contents($this->path);
        if ($contents === false) {
            throw new RuntimeException('Unable to read environment file.');
        }

        foreach ($values as $key => $value) {
            if (! preg_match('/^[A-Z0-9_]+$/', $key)) {
                throw new RuntimeException('Invalid environment key: '.$key);
            }

            $value = $value === null ? '' : (string) $value;
            if (preg_match('/[\r\n]/', $value)) {
                throw new RuntimeException('Environment value must be single-line.');
            }

            $line = $key.'='.$this->formatValue($value);
            $pattern = '/^[ \t]*'.preg_quote($key, '/').'[ \t]*=.*$/m';

            if (preg_match($pattern, $contents)) {
                $contents = preg_replace_callback($pattern, fn () => $line, $contents, 1);
            } else {
                $contents = rtrim($contents, "\n")."\n".$line."\n";
            }
        }

        if (file_put_contents($this->path, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write environment file.');
        }
    }

    private function formatValue(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (preg_match('/^[A-Za-z0-9_\-.\/:+=@,]+$/', $value)) {
            return $value;
        }

        $escaped = str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value);

        return '"'.$escaped.'"';
    }
}
