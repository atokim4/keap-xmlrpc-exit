<?php

declare(strict_types=1);

namespace KeapExit\Tests\Shim;

use KeapExit\Shim\Infusionsoft;

/**
 * The "The shim" snippet from README.md, run as written (withToken + default transport) against the REST v2 stub.
 */
final class ReadmeExampleTest extends StubTestCase
{
    public function testReadmeSnippetRunsAgainstTheSpecValidatedStub(): void
    {
        $groupId = $this->shim()->data()->add('ContactGroup', ['GroupName' => 'Newsletter']);

        $infusionsoft = Infusionsoft::withToken('KeapAK-readme-example', static::$server->baseUrl());

        $id = $infusionsoft->contacts('xml')->addWithDupCheck(['FirstName' => 'Ann', 'Email' => 'ann@example.com'], 'Email');
        self::assertTrue($infusionsoft->contacts('xml')->addToGroup($id, $groupId));
        $rows = $infusionsoft->data()->query('Contact', 100, 0, ['Email' => 'ann%'], ['Id', 'FirstName', 'Email']);
        self::assertTrue($infusionsoft->emails('xml')->optIn('ann@example.com', 'Signed up on the site'));

        self::assertSame([['Id' => $id, 'FirstName' => 'Ann', 'Email' => 'ann@example.com']], $rows);
        self::assertSame($id, $infusionsoft->contacts('xml')->addWithDupCheck(['FirstName' => 'Ann', 'Email' => 'ann@example.com'], 'Email'), 'second call finds the same contact');
        self::assertSame(1, $infusionsoft->emails('xml')->getOptStatus('ann@example.com'));
    }
}
