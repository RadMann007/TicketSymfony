<?php

namespace App\Tests\Asset;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\AssetMapper\AssetMapperInterface;

/**
 * En environnement de test, le bundle Symfonycasts Tailwind ne compile pas le
 * CSS à la demande (`strict_mode: false`). Sans le fichier produit par
 * `bin/console tailwind:build`, l'AssetMapper ne sait pas résoudre l'import
 * `@import "tailwindcss"` de `assets/styles/app.css` et toutes les pages HTML
 * répondent 500. Ce test échoue avec le vrai message si le CSS n'est pas
 * construit avant de lancer PHPUnit.
 */
final class TailwindAssetTest extends KernelTestCase
{
    public function testTheApplicationStylesheetIsCompiledByTailwind(): void
    {
        self::bootKernel();

        $assetMapper = self::getContainer()->get(AssetMapperInterface::class);
        $asset = $assetMapper->getAsset('styles/app.css');

        self::assertNotNull($asset, 'Le CSS applicatif doit exister dans l\'AssetMapper.');
        self::assertNotEmpty($asset->content, 'Le CSS applicatif doit être compilé par Tailwind.');
        self::assertStringNotContainsString('@import "tailwindcss"', (string) $asset->content);
        self::assertStringNotContainsString("@import 'tailwindcss'", (string) $asset->content);
        self::assertStringNotContainsString('@apply', (string) $asset->content);
    }
}
