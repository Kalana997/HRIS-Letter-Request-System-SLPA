<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PortalMailService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PortalMailServiceTest extends TestCase
{
    #[DataProvider('missingSettings')]
    public function test_incomplete_smtp_is_rejected_without_sending_or_logging_secrets(string $setting, string $variable): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.username' => 'sender@example.test',
            'mail.mailers.smtp.password' => 'test-secret',
            'mail.from.address' => 'sender@example.test',
            $setting => '',
        ]);
        Mail::shouldReceive('to')->never();
        Log::shouldReceive('warning')->once()->with('Portal SMTP configuration is incomplete.', ['missing_variables' => [$variable]]);
        Log::shouldReceive('warning')->once()->with('Portal email configuration is unavailable or unsafe.');

        try {
            app(PortalMailService::class)->send(new User(['email' => 'recipient@example.test']), 'otp', ['code' => '123456']);
            $this->fail('Incomplete SMTP must be rejected.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
            $this->assertSame('Email delivery is unavailable. Please try again later.', $exception->getMessage());
        }
    }

    public static function missingSettings(): array
    {
        return [
            'username' => ['mail.mailers.smtp.username', 'MAIL_USERNAME'],
            'password' => ['mail.mailers.smtp.password', 'MAIL_PASSWORD'],
            'sender' => ['mail.from.address', 'MAIL_FROM_ADDRESS'],
            'host' => ['mail.mailers.smtp.host', 'MAIL_HOST'],
        ];
    }

    public function test_delivery_failure_logs_only_class_and_code_and_returns_503(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.username' => 'sender@example.test',
            'mail.mailers.smtp.password' => 'test-secret',
            'mail.from.address' => 'sender@example.test',
        ]);
        Mail::shouldReceive('to')->once()->with('recipient@example.test')->andThrow(new \RuntimeException('test-secret 123456 bearer-token', 530));
        Log::shouldReceive('warning')->once()->with('Portal email delivery failed.', [
            'exception_class' => \RuntimeException::class, 'error_code' => 530,
        ]);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Email delivery is unavailable. Please try again later.');
        app(PortalMailService::class)->send(new User(['email' => 'recipient@example.test']), 'otp', ['code' => '123456']);
    }
}
