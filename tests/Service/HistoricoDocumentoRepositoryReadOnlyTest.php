<?php

namespace App\Tests\Service;

use App\Repository\HistoricoDocumentoRepository;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class HistoricoDocumentoRepositoryReadOnlyTest extends TestCase
{
    public function testTodasLasOperacionesQueEmiteSonSelect(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('executeStatement');
        $connection->expects(self::atLeastOnce())->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql): array {
                self::assertStringStartsWith('SELECT', ltrim($sql));
                return [];
            });

        self::assertSame([], (new HistoricoDocumentoRepository($connection))->search());
    }
}
