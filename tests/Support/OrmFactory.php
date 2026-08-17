<?php

declare(strict_types=1);

namespace Tests\Support;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

/**
 * Настоящий EntityManager поверх sqlite in-memory.
 *
 * Мокать ClassMetadataFactory смысла нет. DeletionService принимает решения по реальным маппингам -
 * getAllMetadata(), тип поля json, состав идентификатора
 */
final class OrmFactory
{
    public static function createEntityManager(): EntityManagerInterface
    {
        $config = ORMSetup::createAttributeMetadataConfiguration(
            paths: [dirname(__DIR__) . '/Fixture/Entity'],
            isDevMode: true,
        );
        $config->setProxyDir(sys_get_temp_dir() . '/deletion-test-proxies');
        $config->setProxyNamespace('DeletionTestProxies');
        $config->setAutoGenerateProxyClasses(true);

        $connection = DriverManager::getConnection(
            ['driver' => 'pdo_sqlite', 'memory' => true],
            $config,
        );

        return new EntityManager($connection, $config);
    }

    public static function createSchema(EntityManagerInterface $em): void
    {
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        // промежуточную таблицу doctrine не маппит специально: модуль работает с ней как с сырой
        // таблицей через атрибут RelationTo
        $em->getConnection()->executeStatement(
            'CREATE TABLE advert_tag_relation (advert_id INTEGER NOT NULL, advert_tag_id INTEGER NOT NULL)'
        );
    }
}
