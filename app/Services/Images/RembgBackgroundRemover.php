<?php

namespace App\Services\Images;

use App\Exceptions\BackgroundRemovalException;
use App\Services\Images\Contracts\BackgroundRemover;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

class RembgBackgroundRemover implements BackgroundRemover
{
    public function remove(string $inputPath, string $outputPath, string $model): void
    {
        $python = trim((string) config('snapcode.rembg.python', 'python'));
        $script = (string) config('snapcode.rembg.script', base_path('scripts/rembg_remove.py'));
        $timeout = max(10, (int) config('snapcode.rembg.timeout', 300));

        if ($python === '') {
            throw new BackgroundRemovalException('REMBG_PYTHON is not configured.', $model);
        }

        if (! is_file($script)) {
            throw new BackgroundRemovalException('rembg helper script was not found: '.$script, $model);
        }

        if (! is_file($inputPath)) {
            throw new BackgroundRemovalException('Input image for rembg does not exist.', $model);
        }

        @unlink($outputPath);

        $process = new Process(
            [$python, $script, '--input', $inputPath, '--output', $outputPath, '--model', $model],
            base_path(),
            $this->buildEnvironment($python),
            null,
            $timeout
        );

        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            throw new BackgroundRemovalException(
                sprintf('rembg timed out after %d seconds (model %s).', $timeout, $model),
                $model,
                $e
            );
        } catch (Throwable $e) {
            throw new BackgroundRemovalException(
                'Failed to start rembg: '.$e->getMessage(),
                $model,
                $e
            );
        }

        if (! $process->isSuccessful()) {
            $error = trim($process->getErrorOutput() ?: $process->getOutput());
            $error = preg_replace('/\s+/', ' ', $error) ?? $error;

            throw new BackgroundRemovalException(
                sprintf('rembg failed for model %s: %s', $model, mb_substr($error !== '' ? $error : 'unknown error', 0, 500)),
                $model
            );
        }

        if (! is_file($outputPath) || filesize($outputPath) === 0) {
            throw new BackgroundRemovalException(
                sprintf('rembg produced no output for model %s.', $model),
                $model
            );
        }

        $header = @file_get_contents($outputPath, false, null, 0, 8);
        if ($header !== "\x89PNG\r\n\x1a\n") {
            throw new BackgroundRemovalException(
                sprintf('rembg output is not a PNG file for model %s.', $model),
                $model
            );
        }
    }

    /**
     * Build the environment for the Python process.
     *
     * Laravel's `serve` command strips environment variables that are not in
     * its whitelist, and with `variables_order=GPCS` $_ENV is empty, so the
     * built-in server can start Python without SystemRoot. Python's asyncio /
     * Winsock then fails with "WinError 10106". Reconstruct the essential
     * variables so rembg works both under `artisan serve` and from the CLI.
     *
     * @return array<string, string>
     */
    private function buildEnvironment(string $python): array
    {
        $env = [];

        foreach (['PATH', 'TEMP', 'TMP', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'WINDIR', 'SystemDrive', 'COMSPEC'] as $key) {
            $value = getenv($key);
            if (is_string($value) && $value !== '') {
                $env[$key] = $value;
            }
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $systemRoot = getenv('SystemRoot');
            if (! is_string($systemRoot) || $systemRoot === '') {
                $systemRoot = getenv('SYSTEMROOT');
            }
            if (! is_string($systemRoot) || $systemRoot === '') {
                $serverValue = $_SERVER['SystemRoot'] ?? $_SERVER['SYSTEMROOT'] ?? $_SERVER['WINDIR'] ?? null;
                $systemRoot = is_string($serverValue) ? $serverValue : '';
            }
            if ($systemRoot === '') {
                $systemRoot = 'C:\\Windows';
            }

            $env['SystemRoot'] = $systemRoot;
            $env['SYSTEMROOT'] = $systemRoot;
            $env['WINDIR'] ??= $systemRoot;

            // Ensure the venv's Scripts directory is on PATH for DLL lookup.
            $pythonDir = dirname($python);
            if ($python !== '' && is_dir($pythonDir)) {
                $basePath = $env['PATH'] ?? ($systemRoot.'\\System32;'.$systemRoot);
                $env['PATH'] = $pythonDir.';'.$basePath;
            }
        }

        return $env;
    }
}
