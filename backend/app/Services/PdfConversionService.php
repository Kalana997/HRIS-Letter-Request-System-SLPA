<?php

namespace App\Services;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

class PdfConversionService
{
    private ?string $verifiedExecutable = null;

    private ?string $windowsUserSid = null;

    public function executable(): ?string
    {
        $configured = config('letter_generation.libreoffice_path');
        if (is_string($configured) && $configured !== '') {
            return is_file($configured) ? realpath($configured) : null;
        }
        $finder = new ExecutableFinder;
        foreach (['soffice.com', 'soffice.exe', 'soffice', 'libreoffice'] as $name) {
            $found = $finder->find($name);
            if ($found && is_file($found)) {
                return realpath($found);
            }
        }
        foreach (['C:/Program Files/LibreOffice/program/soffice.com', 'C:/Program Files/LibreOffice/program/soffice.exe', 'C:/Program Files (x86)/LibreOffice/program/soffice.com', 'C:/Program Files (x86)/LibreOffice/program/soffice.exe'] as $path) {
            if (is_file($path)) {
                return realpath($path);
            }
        }

        return null;
    }

    public function requireAvailable(): string
    {
        $path = $this->executable();
        if ($path !== null && $this->verifiedExecutable !== $path) {
            try {
                $process = new Process([$path, '--version'], null, $this->windowsEnvironment());
                $process->setTimeout(15);
                $process->mustRun();
                if (! preg_match('/^LibreOffice\b/im', $process->getOutput())) {
                    $path = null;
                } else {
                    $this->verifiedExecutable = $path;
                }
            } catch (Throwable $exception) {
                report($exception);
                $path = null;
            }
        }
        if ($path === null) {
            throw new HttpResponseException(response()->json([
                'message' => 'The final letter could not be generated because the local PDF converter is unavailable.',
                'code' => 'PDF_CONVERTER_UNAVAILABLE',
                'required_dependency' => 'LibreOffice',
                'configuration_key' => 'SLPA_LIBREOFFICE_PATH',
            ], 503));
        }

        return $path;
    }

    public function convert(string $docxPath): string
    {
        $executable = $this->requireAvailable();
        $directory = dirname($docxPath);
        $output = $directory.'/'.pathinfo($docxPath, PATHINFO_FILENAME).'.pdf';
        if (file_exists($output) || is_link($output)) {
            throw new HttpResponseException(response()->json(['message' => 'The final letter could not be generated.', 'code' => 'PDF_OUTPUT_ALREADY_EXISTS'], 500));
        }
        $work = $profile = null;
        $process = null;
        $published = false;
        try {
            $id = bin2hex(random_bytes(8));
            $work = $this->workspace('conversion_work_root', $id);
            $profile = $this->workspace('conversion_profile_root', $id);
            foreach ([$work, $profile] as $temporary) {
                $this->restrictWorkspace($temporary);
            }
            $input = $work.'/input.docx';
            $pdf = $work.'/input.pdf';
            if (! is_file($docxPath) || is_link($docxPath) || ! copy($docxPath, $input)) {
                throw new RuntimeException('Unable to stage the generated DOCX.');
            }
            $uri = $this->profileUri($profile);
            $process = new Process([$executable, '-env:UserInstallation='.$uri, '--headless', '--convert-to', 'pdf:writer_pdf_Export', '--outdir', $work, $input], $work, $this->windowsEnvironment());
            $process->setTimeout((float) config('letter_generation.conversion_timeout', 120));
            $process->mustRun();
            if (! $this->validPdf($pdf)) {
                throw new RuntimeException('The converter produced no valid PDF.');
            }
            $destination = fopen($output, 'x+b');
            if ($destination === false) {
                throw new RuntimeException('Unable to reserve the final PDF destination.');
            }
            $published = true;
            $source = null;
            try {
                $source = fopen($pdf, 'rb');
                if ($source === false || stream_copy_to_stream($source, $destination) !== filesize($pdf) || ! fflush($destination)) {
                    throw new RuntimeException('Unable to publish the validated PDF.');
                }
            } finally {
                if (is_resource($source)) {
                    fclose($source);
                }
                fclose($destination);
            }
            clearstatcache(true, $output);
            if (! $this->validPdf($output)) {
                throw new RuntimeException('The published PDF failed validation.');
            }
        } catch (Throwable $exception) {
            Log::error('LibreOffice PDF conversion failed.', [
                'exit_code' => $process?->getExitCode(),
                'stdout' => substr($process?->getOutput() ?? '', 0, 8192),
                'stderr' => substr($process?->getErrorOutput() ?? '', 0, 8192),
                'temp_docx_existed' => $work !== null && is_file($work.'/input.docx'),
                'pdf_produced' => $work !== null && is_file($work.'/input.pdf'),
                'work_path_length' => $work !== null ? strlen($work.'/input.docx') : null,
                'profile_uri_length' => $profile !== null ? strlen($this->profileUri($profile)) : null,
                'exception' => $exception,
            ]);
            if ($published && is_file($output) && ! is_link($output)) {
                unlink($output);
            }
            throw new HttpResponseException(response()->json(['message' => 'The final letter could not be generated because PDF conversion failed.', 'code' => 'PDF_CONVERSION_FAILED'], 500));
        } finally {
            foreach ([$work, $profile] as $temporary) {
                if ($temporary !== null) {
                    $this->removeWorkspace($temporary);
                }
            }
        }

        return $output;
    }

    private function workspace(string $configuration, string $id): string
    {
        $root = config('letter_generation.'.$configuration);
        if (! is_string($root) || $root === '' || is_link($root)) {
            throw new RuntimeException('Invalid conversion staging root.');
        }
        if (! is_dir($root) && ! @mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new RuntimeException('Unable to create the conversion staging root.');
        }
        $resolved = realpath($root);
        if ($resolved === false) {
            throw new RuntimeException('Unable to resolve the conversion staging root.');
        }
        $path = $resolved.'/'.$id;
        if (PHP_OS_FAMILY === 'Windows' && (strlen($path.'/input.docx') > 160 || strlen($this->profileUri($path)) > 200 || ! preg_match('~^[A-Za-z]:/~', str_replace('\\', '/', $resolved)))) {
            throw new RuntimeException('Configure short local conversion staging roots.');
        }
        if (! mkdir($path, 0700)) {
            throw new RuntimeException('Unable to create an isolated conversion workspace.');
        }

        return str_replace('\\', '/', $path);
    }

    private function profileUri(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $uri = 'file:///'.implode('/', array_map('rawurlencode', explode('/', ltrim($normalized, '/'))));

        if (PHP_OS_FAMILY === 'Windows') {
            return preg_replace('/^file:\/\/\/([A-Za-z])%3A\//', 'file:///$1:/', $uri);
        }

        return $uri;
    }

    private function removeWorkspace(string $profile): void
    {
        if (! is_dir($profile) || is_link($profile) || dirname((string) realpath($profile)) !== realpath(dirname($profile)) || ! preg_match('/^[a-f0-9]{16}$/', basename($profile))) {
            return;
        }
        try {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $file) {
                if ($file->isDir() && ! $file->isLink()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }
            rmdir($profile);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function restrictWorkspace(string $path): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return;
        }
        $system = (getenv('SystemRoot') ?: 'C:/Windows').'/System32/';
        if ($this->windowsUserSid === null) {
            $identity = new Process([$system.'whoami.exe', '/user', '/fo', 'csv', '/nh'], null, $this->windowsEnvironment());
            $identity->setTimeout(15);
            $identity->mustRun();
            if (! preg_match('/\bS-1-5-(?:\d+-)*\d+\b/', $identity->getOutput(), $matches)) {
                throw new RuntimeException('Unable to identify the conversion workspace owner.');
            }
            $this->windowsUserSid = $matches[0];
        }
        $permissions = new Process([
            $system.'icacls.exe', $path, '/inheritance:r', '/grant:r',
            '*'.$this->windowsUserSid.':(OI)(CI)F', '*S-1-5-18:(OI)(CI)F', '*S-1-5-32-544:(OI)(CI)F',
        ], null, $this->windowsEnvironment());
        $permissions->setTimeout(15);
        $permissions->mustRun();
    }

    /** @return array<string, string|false>|null */
    private function windowsEnvironment(): ?array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return null;
        }
        $environment = array_fill_keys(array_unique([...array_keys(getenv()), ...array_keys($_ENV), ...array_keys($_SERVER)]), false);
        foreach (['SystemRoot', 'windir', 'SystemDrive', 'PATH', 'PATHEXT', 'COMSPEC', 'TEMP', 'TMP', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'PROGRAMDATA', 'PROGRAMFILES', 'PROGRAMFILES(X86)', 'COMMONPROGRAMFILES', 'HOMEDRIVE', 'HOMEPATH', 'LANG', 'LC_ALL', 'LC_CTYPE'] as $name) {
            $value = getenv($name, true);
            if (is_string($value) && $value !== '') {
                foreach (array_keys($environment) as $existing) {
                    if (strcasecmp($existing, $name) === 0) {
                        unset($environment[$existing]);
                    }
                }
                $environment[$name] = $value;
            }
        }

        return $environment;
    }

    /** Count the explicit page dictionaries emitted by the LibreOffice Writer PDF exporter. */
    public function pageCount(string $path): ?int
    {
        if (! $this->validPdf($path)) {
            return null;
        }
        $pdf = file_get_contents($path);
        if ($pdf === false) {
            return null;
        }
        $count = preg_match_all('~/Type\s*/Page\b~', $pdf);

        return $count > 0 ? $count : null;
    }

    /** Measure the text span of the single-page PDFs emitted by our LibreOffice Writer exporter. */
    public function textHeight(string $path): ?float
    {
        if ($this->pageCount($path) !== 1) {
            return null;
        }
        $pdf = file_get_contents($path);
        if ($pdf === false) {
            return null;
        }
        preg_match_all('~\b(\d+)\s+0\s+obj\b(.*?)\bendobj\b~s', $pdf, $matches, PREG_SET_ORDER);
        $objects = [];
        $contents = null;
        foreach ($matches as $match) {
            $objects[(int) $match[1]] = $match[2];
            if (preg_match('~/Type\s*/Page\b~', $match[2]) && preg_match('~/Contents\s+(\d+)\s+0\s+R\b~', $match[2], $reference)) {
                $contents = (int) $reference[1];
            }
        }
        if ($contents === null || ! isset($objects[$contents]) || ! preg_match('~\bstream\r?\n(.*?)\r?\nendstream\b~s', $objects[$contents], $stream)) {
            return null;
        }
        $data = str_contains($objects[$contents], '/FlateDecode') ? @gzuncompress($stream[1], 32 * 1024 * 1024) : $stream[1];
        if (! is_string($data)) {
            return null;
        }
        preg_match_all('~\bBT\b(.*?)\bET\b~s', $data, $blocks);
        $positions = [];
        $fontSize = 0.0;
        foreach ($blocks[1] as $block) {
            preg_match_all('~/[^\s]+\s+([\d.]+)\s+Tf\b~', $block, $sizes);
            foreach ($sizes[1] as $size) {
                $fontSize = max($fontSize, (float) $size);
            }
            preg_match_all('~((?:-?(?:\d+(?:\.\d*)?|\.\d+)\s+){2,6})(Td|Tm)\b~', $block, $commands, PREG_SET_ORDER);
            $y = 0.0;
            foreach ($commands as $command) {
                $numbers = preg_split('/\s+/', trim($command[1]));
                $y = $command[2] === 'Tm' ? (float) end($numbers) : $y + (float) $numbers[1];
                $positions[] = $y;
            }
        }

        return count($positions) >= 2 && $fontSize > 0 ? max($positions) - min($positions) + $fontSize : null;
    }

    public function validPdf(string $path): bool
    {
        if (! is_file($path) || is_link($path) || filesize($path) < 16) {
            return false;
        }
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            return false;
        }
        try {
            if (fread($stream, 5) !== '%PDF-') {
                return false;
            }
            fseek($stream, max(0, filesize($path) - 2048));

            return str_contains(stream_get_contents($stream), '%%EOF');
        } finally {
            fclose($stream);
        }
    }
}
