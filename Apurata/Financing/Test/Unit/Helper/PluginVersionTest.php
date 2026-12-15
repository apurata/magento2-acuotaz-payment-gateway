<?php

namespace Apurata\Financing\Test\Unit\Helper;

use Apurata\Financing\Helper\PluginVersion;
use Magento\Framework\Module\ModuleListInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The version Apurata records comes from Composer (the release tag); module.xml's setup_version
 * is only a fallback, because raising it would force every merchant to run setup:upgrade.
 */
class PluginVersionTest extends TestCase
{
    public static function choices(): array
    {
        // [composer version, setup_version, expected]
        return [
            'composer release tag' => ['0.4.9', '0.4.4', '0.4.9'],
            'tag with a v prefix' => ['v0.4.9', '0.4.4', '0.4.9'],
            'branch install' => ['dev-master', '0.4.4', 'dev-master'],
            'not installed by composer' => [null, '0.4.4', '0.4.4'],
            'empty composer version' => ['', '0.4.4', '0.4.4'],
            'nothing known' => [null, null, 'unknown'],
            'empty setup_version' => [null, '', 'unknown'],
        ];
    }

    #[DataProvider('choices')]
    public function testPick(?string $composer, ?string $setup, string $expected): void
    {
        $this->assertSame($expected, PluginVersion::pick($composer, $setup));
    }

    public function testFallsBackToSetupVersionWhenComposerDoesNotKnowThePackage(): void
    {
        // The package is not installed in this test environment, as in an app/code install.
        $moduleList = $this->createMock(ModuleListInterface::class);
        $moduleList->method('getOne')->with('Apurata_Financing')->willReturn(['setup_version' => '0.4.4']);

        $this->assertSame('0.4.4', PluginVersion::get($moduleList));
    }

    public function testMissingModuleEntryDoesNotRaise(): void
    {
        $moduleList = $this->createMock(ModuleListInterface::class);
        $moduleList->method('getOne')->willReturn(null);

        $this->assertSame('unknown', PluginVersion::get($moduleList));
    }
}
