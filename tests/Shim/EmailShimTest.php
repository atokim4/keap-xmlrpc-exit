<?php

declare(strict_types=1);

namespace KeapExit\Tests\Shim;

use KeapExit\Shim\ShimFault;

final class EmailShimTest extends StubTestCase
{
    public function testOptInOutRulesMatchXmlRpc(): void
    {
        $shim = $this->shim();
        $shim->contacts('xml')->add(['Email' => 'opt@example.com']);
        $emails = $shim->emails('xml');
        self::assertSame(0, $emails->getOptStatus('opt@example.com'));
        self::assertTrue($emails->optIn('opt@example.com', 'Signed up'));
        self::assertSame(1, $emails->getOptStatus('opt@example.com'));
        self::assertSame('SINGLE_OPT_IN', $emails->status('opt@example.com')['status']);
        self::assertTrue($emails->optOut('opt@example.com', 'Unsubscribed'));
        self::assertFalse($emails->optIn('opt@example.com', 'Retry'), 'opt-out is not overridden');
        self::assertSame(0, $emails->getOptStatus('opt@example.com'));
        $patches = array_filter($this->restLog(), static fn (array $e): bool => $e['op'] === 'updateEmailAddressOptStatus');
        self::assertCount(2, $patches, 'the refused opt-in never reached the API');
    }

    public function testEmailsAreUrlEncodedInThePath(): void
    {
        $shim = $this->shim();
        $shim->contacts('xml')->add(['Email' => 'a+b@example.com']);
        self::assertTrue($shim->emails('xml')->optIn('a+b@example.com', 'Form'));
        self::assertSame(1, $shim->emails('xml')->getOptStatus('A+B@example.com'));
    }

    public function testUnknownAddressIsRecordNotFoundNotASilentSuccess(): void
    {
        try {
            $this->shim()->emails('xml')->optIn('ghost@example.com', 'x');
            self::fail('expected RecordNotFound');
        } catch (ShimFault $e) {
            self::assertSame('RecordNotFound', $e->faultCode);
        }
        $this->expectExceptionMessageMatches('/InvalidParameter/');
        $this->shim()->emails('xml')->getOptStatus('not-an-email');
    }

    public function testSendingEmailIsNotTranslated(): void
    {
        $this->expectException(ShimFault::class);
        $this->shim()->emails('xml')->sendTemplate([1], 2);
    }
}
