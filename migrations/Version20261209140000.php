<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Per-event image credit (author + licence as stated by the source), needed
 * for CC-licensed images where naming the source alone is not enough.
 * Additive and nullable, so the previous release keeps running against it.
 */
final class Version20261209140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'event.image_credit';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event ADD image_credit VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event DROP image_credit');
    }
}
