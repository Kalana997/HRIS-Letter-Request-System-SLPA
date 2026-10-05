<?php

namespace App\Console\Commands;

use App\Services\TemplateFieldDefinitionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('slpa:template-field-inventory')]
#[Description('Print the official DOCX placeholder inventory with exact paragraph contexts and source metadata')]
class TemplateFieldInventory extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(TemplateFieldDefinitionService $fields): int
    {
        $this->line(json_encode($fields->inventory(storage_path('app/letter_templates')), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
