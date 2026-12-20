<?php

declare(strict_types=1);

namespace KeapExit\Tests\XmlRpc;

use fXmlRpc\Parser\XmlReaderParser;
use fXmlRpc\Serializer\XmlWriterSerializer;
use KeapExit\XmlRpc\Base64;
use KeapExit\XmlRpc\Codec;
use KeapExit\XmlRpc\Fault;
use PHPUnit\Framework\TestCase;

final class CodecTest extends TestCase
{
    private Codec $codec;

    protected function setUp(): void
    {
        $this->codec = new Codec();
    }

    public function testDecodesACallSerialisedByTheLegacySdksLibrary(): void
    {
        // infusionsoft/php-sdk sends calls through fXmlRpc; the stub must read them byte-for-byte.
        $xml = (new XmlWriterSerializer())->serialize('DataService.query', [
            'backwards-compatability', 'Contact', 1000, 0, ['Email' => '%@example.com'], ['Id', 'FirstName'], 'Id', true,
        ]);
        [$method, $params] = $this->codec->decodeCall($xml);
        self::assertSame('DataService.query', $method);
        self::assertSame(['backwards-compatability', 'Contact', 1000, 0, ['Email' => '%@example.com'], ['Id', 'FirstName'], 'Id', true], $params);
    }

    public function testLegacyLibraryParsesOurResponses(): void
    {
        $value = [['Id' => 7, 'FirstName' => 'Zoë & <Co>', 'ProductPrice' => 19.99, 'Active' => true, 'Tags' => [1, 2], 'Note' => null]];
        $parsed = (new XmlReaderParser(true))->parse($this->codec->encodeResponse($value));
        self::assertSame([['Id' => 7, 'FirstName' => 'Zoë & <Co>', 'ProductPrice' => 19.99, 'Active' => true, 'Tags' => [1, 2], 'Note' => null]], $parsed);
    }

    public function testLegacyLibraryRaisesOurFaults(): void
    {
        $this->expectException(\fXmlRpc\Exception\FaultException::class);
        $this->expectExceptionMessage('[RecordNotFound]');
        (new XmlReaderParser(true))->parse($this->codec->encodeFault(0, '[RecordNotFound]Record was not found'));
    }

    public function testRoundTripAllTypes(): void
    {
        $date = new \DateTimeImmutable('2026-12-20 10:30:00');
        $xml = $this->codec->encodeCall('FileService.uploadFile', [42, 'a.txt', new Base64("bin\0ary"), $date, 3_000_000_000, -1.5, false, null, []]);
        [, $params] = $this->codec->decodeCall($xml);
        self::assertSame(42, $params[0]);
        self::assertInstanceOf(Base64::class, $params[2]);
        self::assertSame("bin\0ary", $params[2]->bytes);
        self::assertInstanceOf(\DateTimeImmutable::class, $params[3]);
        self::assertSame('20261220T10:30:00', $params[3]->format('Ymd\TH:i:s'));
        self::assertSame([3_000_000_000, -1.5, false, null, []], array_slice($params, 4));
    }

    public function testDecodeResponseThrowsFault(): void
    {
        try {
            $this->codec->decodeResponse($this->codec->encodeFault(2, '[InvalidKey]Invalid Key'));
            self::fail('expected fault');
        } catch (Fault $f) {
            self::assertSame(2, $f->faultCode);
            self::assertSame('[InvalidKey]Invalid Key', $f->faultString);
        }
    }

    public function testUntypedValueIsString(): void
    {
        self::assertSame('plain', $this->codec->decodeResponse('<methodResponse><params><param><value>plain</value></param></params></methodResponse>'));
        self::assertSame(5, $this->codec->decodeResponse('<methodResponse><params><param><value><i4> 5 </i4></value></param></params></methodResponse>'));
    }

    public function testDoctypeRefused(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->codec->decodeCall('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><methodCall><methodName>&e;</methodName></methodCall>');
    }

    public function testMalformedDocumentsRejected(): void
    {
        foreach (['not xml', '<methodResponse/>', '<methodCall><params/></methodCall>', '<methodResponse><params><param><value><boolean>yes</boolean></value></param></params></methodResponse>'] as $bad) {
            try {
                str_contains($bad, 'methodCall') ? $this->codec->decodeCall($bad) : $this->codec->decodeResponse($bad);
                self::fail('accepted: ' . $bad);
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRejectsUnencodableValuesAndBadMethodNames(): void
    {
        foreach ([fn () => $this->codec->encodeResponse(new \stdClass()), fn () => $this->codec->encodeResponse(NAN), fn () => $this->codec->encodeCall('bad method<', [])] as $call) {
            try {
                $call();
                self::fail('accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDoublesKeepShortestForm(): void
    {
        self::assertStringContainsString('<double>19.99</double>', $this->codec->encodeResponse(19.99));
        self::assertStringContainsString('<double>0.1</double>', $this->codec->encodeResponse(0.1));
    }
}
