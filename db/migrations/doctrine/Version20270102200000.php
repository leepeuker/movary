<?php declare(strict_types=1);

namespace Movary\DatabaseMigration;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102200000 extends AbstractMigration
{
    public function getDescription() : string
    {
        return 'Add private-by-default location sharing';
    }

    public function isTransactional() : bool
    {
        return $this->platform instanceof SQLitePlatform;
    }

    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
    public function up(Schema $schema) : void
    {
        $this->addSql('ALTER TABLE `location` ADD is_public BOOLEAN NOT NULL DEFAULT 0');
    }

    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
    public function down(Schema $schema) : void
    {
        $this->addSql('ALTER TABLE `location` DROP COLUMN is_public');
    }
}
