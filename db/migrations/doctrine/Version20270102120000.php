<?php declare(strict_types=1);

namespace Movary\DatabaseMigration;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102120000 extends AbstractMigration
{
    public function getDescription() : string
    {
        return 'Remember the last TOTP time step used for sign-in';
    }

    public function isTransactional() : bool
    {
        return $this->platform instanceof SQLitePlatform;
    }

    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
    public function up(Schema $schema) : void
    {
        $this->addSql('ALTER TABLE `user` ADD totp_last_used_step BIGINT DEFAULT NULL');
    }

    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
    public function down(Schema $schema) : void
    {
        $this->addSql('ALTER TABLE `user` DROP COLUMN totp_last_used_step');
    }
}
