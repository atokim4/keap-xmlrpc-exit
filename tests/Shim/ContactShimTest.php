<?php

declare(strict_types=1);

namespace KeapExit\Tests\Shim;

use KeapExit\Shim\ShimFault;
use PHPUnit\Framework\Attributes\DataProvider;

final class ContactShimTest extends StubTestCase
{
    public function testAddMapsFlatFieldsToRestSlotsAndLoadMapsBack(): void
    {
        $contacts = $this->shim()->contacts('xml');
        $id = $contacts->add([
            'FirstName' => 'Ada', 'LastName' => 'Lovelace', 'Email' => 'ada@example.com', 'EmailAddress2' => 'ada@work.example',
            'Phone1' => '555-0100', 'Phone1Ext' => '12', 'Phone2' => '555-0200', 'JobTitle' => 'Analyst',
            'StreetAddress1' => '1 Main St', 'City' => 'Phoenix', 'State' => 'AZ', 'Country' => 'USA', 'PostalCode' => '85001',
            'Address2Street1' => '9 Dock Rd', 'City2' => 'Tempe', 'Birthday' => '1815-12-10', 'OwnerID' => 7, 'Fax1' => '555-0300',
        ]);
        self::assertSame(1, $id);
        $stored = static::$server->state()['tables']['contacts']['1'];
        self::assertSame([['email' => 'ada@example.com', 'field' => 'EMAIL1'], ['email' => 'ada@work.example', 'field' => 'EMAIL2']], array_map(static fn (array $e): array => ['email' => $e['email'], 'field' => $e['field']], $stored['email_addresses']));
        self::assertEquals(['field' => 'BILLING', 'line1' => '1 Main St', 'locality' => 'Phoenix', 'postal_code' => '85001', 'country_code' => 'USA', 'region_code' => 'US-AZ'], $stored['addresses'][0]);
        self::assertSame('1815-12-10', $stored['birth_date']);
        self::assertSame('7', $stored['owner_id']);

        $loaded = $contacts->load($id, ['Id', 'FirstName', 'Email', 'EmailAddress2', 'Phone1', 'Phone1Ext', 'Phone2', 'City', 'State', 'Country', 'Address2Street1', 'City2', 'Birthday', 'OwnerID', 'Fax1', 'JobTitle', 'Website', 'DateCreated']);
        self::assertSame(1, $loaded['Id']);
        self::assertSame('ada@work.example', $loaded['EmailAddress2']);
        self::assertSame('12', $loaded['Phone1Ext']);
        self::assertSame('AZ', $loaded['State'], 'US-AZ on the wire, AZ for the legacy caller');
        self::assertSame(7, $loaded['OwnerID']);
        self::assertEquals(new \DateTimeImmutable('1815-12-10 00:00:00', new \DateTimeZone('UTC')), $loaded['Birthday']);
        self::assertInstanceOf(\DateTimeImmutable::class, $loaded['DateCreated']);
        self::assertArrayNotHasKey('Website', $loaded, 'empty fields are omitted like XML-RPC');
    }

    public function testUpdatingEmailKeepsTheOtherEmailSlotsAndPhones(): void
    {
        $contacts = $this->shim()->contacts('xml');
        $id = $contacts->add(['FirstName' => 'Ada', 'Email' => 'old@example.com', 'EmailAddress2' => 'keep@example.com', 'Phone1' => '555-0100']);
        self::assertSame($id, $contacts->update($id, ['Email' => 'new@example.com']));
        $loaded = $contacts->load($id, ['Email', 'EmailAddress2', 'Phone1', 'FirstName']);
        self::assertSame(['Email' => 'new@example.com', 'EmailAddress2' => 'keep@example.com', 'Phone1' => '555-0100', 'FirstName' => 'Ada'], $loaded, 'requested field order, like XML-RPC');
        $patch = array_values(array_filter($this->restLog(), static fn (array $e): bool => $e['op'] === 'updateContact'));
        self::assertSame('email_addresses', $patch[0]['query']['update_mask']);
    }

    public function testClearingAnEmailSlotRemovesOnlyThatSlot(): void
    {
        $contacts = $this->shim()->contacts('xml');
        $id = $contacts->add(['Email' => 'a@example.com', 'EmailAddress2' => 'b@example.com']);
        $contacts->update($id, ['EmailAddress2' => '']);
        self::assertSame(['Email' => 'a@example.com'], $contacts->load($id, ['Email', 'EmailAddress2']));
    }

    public function testScalarUpdateSendsOnlyThatPropertyInTheMask(): void
    {
        $contacts = $this->shim()->contacts('xml');
        $id = $contacts->add(['FirstName' => 'Ada', 'LastName' => 'Byron']);
        $contacts->update($id, ['LastName' => 'Lovelace', 'Nickname' => 'Countess']);
        $patch = array_values(array_filter($this->restLog(), static fn (array $e): bool => $e['op'] === 'updateContact'));
        self::assertSame('family_name,preferred_name', $patch[0]['query']['update_mask']);
        self::assertSame(['FirstName' => 'Ada', 'LastName' => 'Lovelace', 'Nickname' => 'Countess'], $contacts->load($id, ['FirstName', 'LastName', 'Nickname']));
        self::assertCount(0, array_filter($this->restLog(), static fn (array $e): bool => $e['op'] === 'getContact' && ($e['query']['fields'] ?? '') === 'id,email_addresses,phone_numbers,fax_numbers,addresses'), 'no read-before-write for scalars');
    }

    public function testLongNameCountryAndStateAreSentAsDeprecatedFieldsWithAWarning(): void
    {
        $shim = $this->shim();
        $id = $shim->contacts('xml')->add(['City' => 'Lyon', 'State' => 'Rhone', 'Country' => 'France']);
        $stored = static::$server->state()['tables']['contacts'][(string) $id];
        self::assertEquals(['field' => 'BILLING', 'locality' => 'Lyon', 'country' => 'France', 'region' => 'Rhone'], $stored['addresses'][0]);
        self::assertCount(2, $shim->warnings());
        self::assertStringContainsString('ISO 3166-1 alpha-3', $shim->warnings()[0]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function rejectedWrites(): iterable
    {
        yield 'password' => [['Password' => 'x'], 'NoRestEquivalent'];
        yield 'username' => [['Username' => 'x'], 'NoRestEquivalent'];
        yield 'company name' => [['Company' => 'Acme'], 'NoRestEquivalent'];
        yield 'groups' => [['Groups' => '1,2'], 'NoRestEquivalent'];
        yield 'date created' => [['DateCreated' => '2020-01-01'], 'NoRestEquivalent'];
        yield 'lead source name' => [['Leadsource' => 'Google'], 'NoRestEquivalent'];
        yield 'notes' => [['ContactNotes' => 'hi'], 'NoRestEquivalent'];
        yield 'unknown' => [['ShoeSize' => '42'], 'NoFieldFound'];
        yield 'bad birthday' => [['Birthday' => 'soon'], 'InvalidParameter'];
        yield 'bad owner' => [['OwnerID' => 'boss'], 'InvalidParameter'];
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('rejectedWrites')]
    public function testWritesThatWouldLoseDataFailLoudly(array $values, string $code): void
    {
        try {
            $this->shim()->contacts('xml')->add(['FirstName' => 'X'] + $values);
            self::fail('expected ' . $code);
        } catch (ShimFault $e) {
            self::assertSame($code, $e->faultCode);
        }
        self::assertSame([], array_filter($this->restLog(), static fn (array $e): bool => $e['op'] === 'createContact'), 'nothing was sent');
    }

    public function testLoadOfAnUnmappedFieldFails(): void
    {
        $contacts = $this->shim()->contacts('xml');
        $id = $contacts->add(['FirstName' => 'Ada']);
        $this->expectExceptionMessageMatches('/^\[NoRestEquivalent\]Contact\.Password/');
        $contacts->load($id, ['FirstName', 'Password']);
    }

    public function testLoadMissingContactIsRecordNotFound(): void
    {
        $this->expectExceptionMessageMatches('/^\[RecordNotFound\]/');
        $this->shim()->contacts('xml')->load(99, ['Id']);
    }

    public function testUpdateMissingContactIsRecordNotFound(): void
    {
        $this->expectExceptionMessageMatches('/^\[RecordNotFound\]/');
        $this->shim()->contacts('xml')->update(99, ['FirstName' => 'X']);
    }

    public function testDupCheckUpdatesTheExistingContact(): void
    {
        $contacts = $this->shim()->contacts('xml');
        $id = $contacts->add(['FirstName' => 'Ada', 'Email' => 'ada@example.com']);
        self::assertSame($id, $contacts->addWithDupCheck(['FirstName' => 'Augusta', 'Email' => 'ADA@example.com'], 'Email'));
        self::assertSame(['FirstName' => 'Augusta'], $contacts->load($id, ['FirstName']));
        self::assertNotSame($id, $contacts->addWithDupCheck(['FirstName' => 'Other', 'Email' => 'ada@example.com'], 'EmailAndName'));
        $this->expectExceptionMessageMatches('/InvalidParameter/');
        $contacts->addWithDupCheck(['Email' => 'x@example.com'], 'Phone');
    }

    public function testFindByEmailPushesTheEmailFilterDown(): void
    {
        $contacts = $this->shim()->contacts('xml');
        $contacts->add(['FirstName' => 'Other', 'Email' => 'other@example.com']);
        $id = $contacts->add(['FirstName' => 'Ada', 'Email' => 'ada@example.com']);
        self::assertSame([['Id' => $id, 'FirstName' => 'Ada']], $contacts->findByEmail('ada@example.com', ['Id', 'FirstName']));
        $list = array_values(array_filter($this->restLog(), static fn (array $e): bool => $e['op'] === 'listContacts'));
        self::assertSame('email==ada@example.com', $list[0]['query']['filter']);
    }

    public function testFindByEmailIgnoresSecondaryEmailMatchesLikeXmlRpc(): void
    {
        $contacts = $this->shim()->contacts('xml');
        $contacts->add(['FirstName' => 'Second', 'Email' => 'x@example.com', 'EmailAddress2' => 'ada@example.com']);
        self::assertSame([], $contacts->findByEmail('ada@example.com', ['Id']), 'REST `email` matches any slot; XML-RPC Email is EMAIL1 only');
    }

    public function testGroupsAreTags(): void
    {
        $shim = $this->shim();
        $tag = $shim->data()->add('ContactGroup', ['GroupName' => 'Customer', 'GroupDescription' => 'Paid once']);
        $id = $shim->contacts('xml')->add(['FirstName' => 'Ada']);
        self::assertTrue($shim->contacts('xml')->addToGroup($id, $tag));
        self::assertTrue($shim->contacts('xml')->addToGroup($id, $tag), 'already tagged is still true');
        self::assertSame(['Groups' => (string) $tag], $shim->contacts('xml')->load($id, ['Groups']));
        self::assertTrue($shim->contacts('xml')->removeFromGroup($id, $tag));
        self::assertSame([], $shim->contacts('xml')->load($id, ['Groups']));
    }

    public function testAddToGroupWithMissingTagOrContactIsRecordNotFound(): void
    {
        $shim = $this->shim();
        $tag = $shim->data()->add('ContactGroup', ['GroupName' => 'T']);
        try {
            $shim->contacts('xml')->addToGroup(1, 99);
            self::fail('missing tag');
        } catch (ShimFault $e) {
            self::assertSame('RecordNotFound', $e->faultCode);
        }
        $this->expectExceptionMessageMatches('/RecordNotFound/');
        $shim->contacts('xml')->addToGroup(42, $tag);
    }

    public function testMergeKeepsTheFirstContact(): void
    {
        $contacts = $this->shim()->contacts('xml');
        $a = $contacts->add(['FirstName' => 'Keep']);
        $b = $contacts->add(['FirstName' => 'Drop', 'JobTitle' => 'CTO']);
        self::assertTrue($contacts->merge($a, $b));
        self::assertSame(['FirstName' => 'Keep', 'JobTitle' => 'CTO'], $contacts->load($a, ['FirstName', 'JobTitle']));
        $this->expectExceptionMessageMatches('/RecordNotFound/');
        $contacts->load($b, ['Id']);
    }

    public function testMergeWithItselfIsInvalid(): void
    {
        $this->expectExceptionMessageMatches('/InvalidParameter/');
        $this->shim()->contacts('xml')->merge(1, 1);
    }

    public function testCampaignMethodsExplainWhyFromTheAtlas(): void
    {
        try {
            $this->shim()->contacts('xml')->runActionSequence(1, 2);
            self::fail('expected a fault');
        } catch (ShimFault $e) {
            self::assertSame('NoRestEquivalent', $e->faultCode);
        }
        $this->expectExceptionMessageMatches('/NotMapped.*addContactsToCampaignSequence/');
        $this->shim()->contacts('xml')->addToCampaign(1, 2);
    }

    public function testRestV1ServicesAreOutOfScope(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->shim()->contacts('rest');
    }

    public function testLegacyXmlRpcKeyIsRefusedWithAnExplanation(): void
    {
        $this->expectExceptionMessageMatches('/legacy 32-hex XML-RPC API key/');
        \KeapExit\Shim\Infusionsoft::withToken(str_repeat('ab', 16));
    }
}
