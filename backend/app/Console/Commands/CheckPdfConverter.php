<?php

namespace App\Console\Commands;

use App\Services\PdfConversionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

#[Signature('slpa:check-pdf-converter')]
#[Description('Detect and verify the local LibreOffice PDF converter without creating documents')]
class CheckPdfConverter extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(PdfConversionService $converter): int
    {
        $path = $converter->executable();
        if ($path === null) {
            $this->error('LibreOffice is unavailable. Install LibreOffice and set SLPA_LIBREOFFICE_PATH to the actual program/soffice.com executable, then clear Laravel config cache.');

            return self::FAILURE;
        }
        try {
            $process = new Process([$path, '--version']);
            $process->setTimeout(15);
            $process->mustRun();
            if (! preg_match('/^LibreOffice\b/im', $process->getOutput())) {
                $this->error('The configured executable is not a verified LibreOffice converter.');

                return self::FAILURE;
            }
            $this->info('Converter: '.$path);
            $this->line(trim($process->getOutput()));
        } catch (\Throwable $exception) {
            $this->error('The detected LibreOffice executable could not run. Check its installation and permissions.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
