<?php
declare(strict_types=1);

namespace AndreasKastl\Openweatherapi\Updates;

// TYPO3 14 moved upgrade wizard classes from EXT:install to EXT:core.
if (class_exists(\TYPO3\CMS\Core\Upgrades\AbstractListTypeToCTypeUpdate::class)) {
    class_alias(
        \TYPO3\CMS\Core\Upgrades\AbstractListTypeToCTypeUpdate::class,
        __NAMESPACE__ . '\AbstractListTypeToCTypeUpdate'
    );
    class_alias(
        \TYPO3\CMS\Core\Attribute\UpgradeWizard::class,
        __NAMESPACE__ . '\UpgradeWizard'
    );
} else {
    class_alias(
        \TYPO3\CMS\Install\Updates\AbstractListTypeToCTypeUpdate::class,
        __NAMESPACE__ . '\AbstractListTypeToCTypeUpdate'
    );
    class_alias(
        \TYPO3\CMS\Install\Attribute\UpgradeWizard::class,
        __NAMESPACE__ . '\UpgradeWizard'
    );
}

#[UpgradeWizard('openweatherapiCTypeMigration')]
final class OpenweatherapiCTypeMigration extends AbstractListTypeToCTypeUpdate
{
    protected function getListTypeToCTypeMapping(): array
    {
        return ['openweatherapi_weather' => 'openweatherapi_weather'];
    }

    public function getTitle(): string
    {
        return 'Migrate Openweather API plugins to content elements';
    }

    public function getDescription(): string
    {
        return 'Migrate existing Openweather API plugin records from the deprecated list type to the content element type.';
    }
}
