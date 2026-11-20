<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\WooCommerce\Webhook\WebhookSignature;

final class WebhookSignatureTest extends TestCase
{
    private const SECRET = 'whsec_test';
    private const T = 1794407525;
    private const BODY = '{"id":1,"type":"package.delivered"}';

    public function testAcceptsValidSignature(): void
    {
        $header = WebhookSignature::sign(self::BODY, self::SECRET, self::T);
        $this->assertTrue(WebhookSignature::verify(self::BODY, $header, self::SECRET, self::T));
    }

    public function testRejectsModifiedBody(): void
    {
        $header = WebhookSignature::sign(self::BODY, self::SECRET, self::T);
        $this->assertFalse(WebhookSignature::verify(self::BODY . ' ', $header, self::SECRET, self::T));
    }

    public function testRejectsWrongSecret(): void
    {
        $header = WebhookSignature::sign(self::BODY, self::SECRET, self::T);
        $this->assertFalse(WebhookSignature::verify(self::BODY, $header, 'whsec_other', self::T));
    }

    public function testFiveMinuteTolerance(): void
    {
        $header = WebhookSignature::sign(self::BODY, self::SECRET, self::T);
        $this->assertTrue(WebhookSignature::verify(self::BODY, $header, self::SECRET, self::T + 300));
        $this->assertFalse(WebhookSignature::verify(self::BODY, $header, self::SECRET, self::T + 301));
        $this->assertFalse(WebhookSignature::verify(self::BODY, $header, self::SECRET, self::T - 301));
    }

    public function testAcceptsOldOrNewSecretDuringRotation(): void
    {
        $header = WebhookSignature::sign(self::BODY, self::SECRET, self::T);
        $this->assertTrue(WebhookSignature::verify(self::BODY, $header, ['whsec_old', self::SECRET], self::T));
    }

    public function testRejectsMissingOrMalformedHeader(): void
    {
        $this->assertFalse(WebhookSignature::verify(self::BODY, null, self::SECRET, self::T));
        $this->assertFalse(WebhookSignature::verify(self::BODY, '', self::SECRET, self::T));
        $this->assertFalse(WebhookSignature::verify(self::BODY, 't=abc,v1=xyz', self::SECRET, self::T));
        $this->assertFalse(WebhookSignature::verify(self::BODY, 'v1=' . str_repeat('a', 64), self::SECRET, self::T));
    }

    /**
     * Exemple officiel : https://docs.tassi.pro/fr/webhooks/signatures
     * Le corps doit être copié tel quel depuis la page, sur une seule ligne, sans retour à la ligne final,
     * dans tests/fixtures/webhook-signature-example.json.
     */
    public function testOfficialDocumentationExample(): void
    {
        $file = __DIR__ . '/../fixtures/webhook-signature-example.json';
        if (!is_file($file)) {
            $this->markTestSkipped('Copier le corps de l\'exemple de la doc dans tests/fixtures/webhook-signature-example.json');
        }
        $body = (string) file_get_contents($file);
        $header = 't=1794407525,v1=689412a880a8aaacdc601e0ee77bdb8cbc3500c6491489d6c085dc9a86c90b2c';
        $secret = 'whsec_5b0d6c0f2a7e4e1c9d8b3a2f6e7c1d0a9b8c7d6e5f4a3b2c';

        $this->assertTrue(WebhookSignature::verify($body, $header, $secret, 1794407525), 'Le corps de l\'exemple doit être accepté.');
        $this->assertFalse(WebhookSignature::verify($body . 'x', $header, $secret, 1794407525), 'Un caractère de plus doit être refusé.');
    }
}
