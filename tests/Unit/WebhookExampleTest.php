<?php

declare(strict_types=1);

namespace Tassi\WooCommerce\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tassi\Exception\SignatureVerificationException;
use Tassi\Webhook;

/**
 * La vérification des signatures est faite par tassi-php (Tassi\Webhook), testée dans la bibliothèque.
 * Ici : on vérifie que la version installée accepte l'exemple officiel de la documentation,
 * avec exactement les paramètres utilisés par WebhookController.
 */
final class WebhookExampleTest extends TestCase
{
    public function testRoundTripAsUsedByTheController(): void
    {
        $body = '{"id":1,"type":"package.delivered"}';
        $header = Webhook::signatureHeader($body, 1794407525, 'whsec_test');

        $event = Webhook::constructEvent($body, $header, 'whsec_test', now: 1794407525);
        $this->assertSame('package.delivered', $event['type']);

        $this->expectException(SignatureVerificationException::class);
        Webhook::constructEvent($body . ' ', $header, 'whsec_test', now: 1794407525);
    }

    /**
     * Exemple officiel : https://docs.tassi.pro/fr/webhooks/signatures
     * Copier le corps tel quel, sur une seule ligne et sans retour à la ligne final,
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

        $event = Webhook::constructEvent($body, $header, $secret, now: 1794407525);
        $this->assertSame('package.delivered', $event['type']);

        $this->expectException(SignatureVerificationException::class);
        Webhook::constructEvent($body . 'x', $header, $secret, now: 1794407525);
    }
}
