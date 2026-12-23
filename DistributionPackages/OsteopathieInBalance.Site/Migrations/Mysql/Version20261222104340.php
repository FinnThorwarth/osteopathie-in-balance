<?php

declare(strict_types=1);

namespace Neos\Flow\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222104340 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Newsletter lists, subscriptions, opt-in and dispatch queue';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform,
            "Migration can only be executed safely on '\Doctrine\DBAL\Platforms\AbstractMySQLPlatform'."
        );

        $this->addSql('CREATE TABLE oib_newsletter_dispatch (persistence_object_identifier VARCHAR(40) NOT NULL, newsletterlist VARCHAR(40) DEFAULT NULL, nodeaggregateid VARCHAR(64) NOT NULL, listname VARCHAR(255) DEFAULT NULL, subject VARCHAR(255) NOT NULL, html LONGTEXT NOT NULL, plaintext LONGTEXT NOT NULL, status VARCHAR(20) NOT NULL, createdat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', finishedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX IDX_406162B9E186D7AF (newsletterlist), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE oib_newsletter_dispatchitem (persistence_object_identifier VARCHAR(40) NOT NULL, dispatch VARCHAR(40) DEFAULT NULL, subscriber VARCHAR(40) DEFAULT NULL, status VARCHAR(20) NOT NULL, sentat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', error LONGTEXT DEFAULT NULL, attempts INT NOT NULL, INDEX IDX_3E0820368612665A (dispatch), INDEX IDX_3E082036AD005B69 (subscriber), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE oib_newsletter_listmembership (persistence_object_identifier VARCHAR(40) NOT NULL, subscriber VARCHAR(40) NOT NULL, newsletterlist VARCHAR(40) NOT NULL, status VARCHAR(20) NOT NULL, createdat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', confirmedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', confirmationip VARCHAR(45) DEFAULT NULL, unsubscribedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', confirmationtoken VARCHAR(64) DEFAULT NULL, unsubscribetoken VARCHAR(64) NOT NULL, UNIQUE INDEX UNIQ_F57559FD5E5D866 (confirmationtoken), UNIQUE INDEX UNIQ_F57559F82919D13 (unsubscribetoken), INDEX IDX_F57559FAD005B69 (subscriber), INDEX IDX_F57559FE186D7AF (newsletterlist), UNIQUE INDEX UNIQ_F57559FAD005B69E186D7AF (subscriber, newsletterlist), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE oib_newsletter_newsletterlist (persistence_object_identifier VARCHAR(40) NOT NULL, identifier VARCHAR(64) NOT NULL, name VARCHAR(255) NOT NULL, description LONGTEXT DEFAULT NULL, isdefault TINYINT(1) NOT NULL, openforsignup TINYINT(1) NOT NULL, createdat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', UNIQUE INDEX flow_identity_oib_newsletter_newsletterlist (identifier), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE oib_newsletter_subscriber (persistence_object_identifier VARCHAR(40) NOT NULL, email VARCHAR(255) NOT NULL, name VARCHAR(255) DEFAULT NULL, status VARCHAR(20) NOT NULL, createdat DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', confirmedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', unsubscribedat DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', confirmationip VARCHAR(45) DEFAULT NULL, signupip VARCHAR(45) DEFAULT NULL, UNIQUE INDEX flow_identity_oib_newsletter_subscriber (email), PRIMARY KEY(persistence_object_identifier)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE oib_newsletter_dispatch ADD CONSTRAINT FK_406162B9E186D7AF FOREIGN KEY (newsletterlist) REFERENCES oib_newsletter_newsletterlist (persistence_object_identifier) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE oib_newsletter_dispatchitem ADD CONSTRAINT FK_3E0820368612665A FOREIGN KEY (dispatch) REFERENCES oib_newsletter_dispatch (persistence_object_identifier)');
        $this->addSql('ALTER TABLE oib_newsletter_dispatchitem ADD CONSTRAINT FK_3E082036AD005B69 FOREIGN KEY (subscriber) REFERENCES oib_newsletter_subscriber (persistence_object_identifier)');
        $this->addSql('ALTER TABLE oib_newsletter_listmembership ADD CONSTRAINT FK_F57559FAD005B69 FOREIGN KEY (subscriber) REFERENCES oib_newsletter_subscriber (persistence_object_identifier)');
        $this->addSql('ALTER TABLE oib_newsletter_listmembership ADD CONSTRAINT FK_F57559FE186D7AF FOREIGN KEY (newsletterlist) REFERENCES oib_newsletter_newsletterlist (persistence_object_identifier)');
        $this->addSql("INSERT INTO oib_newsletter_newsletterlist (persistence_object_identifier, identifier, name, isdefault, openforsignup, createdat) VALUES (UUID(), 'newsletter', 'Newsletter', 1, 1, NOW())");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform,
            "Migration can only be executed safely on '\Doctrine\DBAL\Platforms\AbstractMySQLPlatform'."
        );

        $this->addSql('ALTER TABLE oib_newsletter_dispatch DROP FOREIGN KEY FK_406162B9E186D7AF');
        $this->addSql('ALTER TABLE oib_newsletter_dispatchitem DROP FOREIGN KEY FK_3E0820368612665A');
        $this->addSql('ALTER TABLE oib_newsletter_dispatchitem DROP FOREIGN KEY FK_3E082036AD005B69');
        $this->addSql('ALTER TABLE oib_newsletter_listmembership DROP FOREIGN KEY FK_F57559FAD005B69');
        $this->addSql('ALTER TABLE oib_newsletter_listmembership DROP FOREIGN KEY FK_F57559FE186D7AF');
        $this->addSql('DROP TABLE oib_newsletter_dispatch');
        $this->addSql('DROP TABLE oib_newsletter_dispatchitem');
        $this->addSql('DROP TABLE oib_newsletter_listmembership');
        $this->addSql('DROP TABLE oib_newsletter_newsletterlist');
        $this->addSql('DROP TABLE oib_newsletter_subscriber');
    }
}
