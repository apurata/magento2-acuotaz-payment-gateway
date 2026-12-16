<?php

namespace Apurata\Financing\Helper;

use Magento\Framework\Module\ModuleListInterface;

/**
 * Version of the plugin that Apurata records for each merchant.
 *
 * It comes from Composer, which takes it from the release tag. module.xml's setup_version cannot
 * carry it: raising it makes Magento answer every request with "Please upgrade your database"
 * until the merchant runs setup:upgrade, so it stays at 0.4.4 and is only the fallback for
 * installs that do not go through Composer (copied into app/code).
 */
class PluginVersion
{
    public const PACKAGE = 'apurata/financing';
    public const MODULE = 'Apurata_Financing';

    public static function get(ModuleListInterface $moduleList): string
    {
        $setupVersion = $moduleList->getOne(self::MODULE)['setup_version'] ?? null;
        return self::pick(self::installedByComposer(), is_string($setupVersion) ? $setupVersion : null);
    }

    public static function pick(?string $composerVersion, ?string $setupVersion): string
    {
        $composerVersion = $composerVersion === null ? '' : ltrim(trim($composerVersion), 'vV');
        if ($composerVersion !== '') {
            return $composerVersion;
        }
        return $setupVersion !== null && $setupVersion !== '' ? $setupVersion : 'unknown';
    }

    private static function installedByComposer(): ?string
    {
        try {
            if (!class_exists(\Composer\InstalledVersions::class)
                || !\Composer\InstalledVersions::isInstalled(self::PACKAGE)) {
                return null;
            }
            $version = \Composer\InstalledVersions::getPrettyVersion(self::PACKAGE);
        } catch (\Throwable $e) {
            return null;
        }
        return is_string($version) ? $version : null;
    }
}
