<?php

declare(strict_types=1);

namespace Kintai\Bundles\Timeclock\Tests;

use Kintai\Bundles\Timeclock\FournisseurTimeclock;
use Kintai\Bundles\Timeclock\TimeclockBundle;
use Kintai\Contract\Bundle;
use Kintai\Contract\Manifest;
use PHPUnit\Framework\TestCase as BaseTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Le bundle respecte le contrat : manifeste valide, rien de l'application importé, langues alignées, déclarations conformes. */
final class BundleTest extends BaseTestCase
{
    private const RACINE = __DIR__.'/..';

    private const PERMISSIONS = ['timeclock.clock', 'timeclock.view', 'timeclock.manage'];

    public function test_le_manifeste_est_valide_et_compatible(): void
    {
        $manifest = Manifest::fromFile(self::RACINE.'/bundle.json');

        $this->assertSame('timeclock', $manifest->slug);
        $this->assertSame('officiel', $manifest->confiance);
        $this->assertSame('0.1.0', $manifest->version);
        $this->assertSame(1, $manifest->contrat);
        // Révision 6 : fournisseur de pointages (3) et droits par magasin via `DroitsMagasin` ; ni notifications ni écriture de shifts.
        $this->assertSame(6, $manifest->contratRevision);
        $this->assertSame(TimeclockBundle::class, $manifest->classe);
        $this->assertNull($manifest->compatibleAvec('0.0.1'));
    }

    /** @return list<string> */
    private function fichiersPhpEtVues(): array
    {
        $fichiers = [
            self::RACINE.'/routes.php',
            ...glob(self::RACINE.'/database/migrations/*.php') ?: [],
            ...glob(self::RACINE.'/resources/views/*.blade.php') ?: [],
            ...glob(self::RACINE.'/resources/views/*/*.blade.php') ?: [],
        ];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::RACINE.'/src')) as $fichier) {
            if ($fichier->isFile() && $fichier->getExtension() === 'php') {
                $fichiers[] = $fichier->getPathname();
            }
        }

        return $fichiers;
    }

    public function test_le_bundle_ne_depend_que_du_contrat_et_de_la_bibliotheque_illuminate(): void
    {
        $this->assertGreaterThanOrEqual(10, count($this->fichiersPhpEtVues()));

        foreach ($this->fichiersPhpEtVues() as $fichier) {
            $contenu = (string) file_get_contents($fichier);
            $this->assertDoesNotMatchRegularExpression('/^use App\\\\/m', $contenu, $fichier);
            $this->assertStringNotContainsString('App\\', str_replace('Kintai\\Bundles\\Timeclock\\', '', $contenu), $fichier);
            $this->assertDoesNotMatchRegularExpression('/style\s*=|onclick\s*=|<script/i', $contenu, $fichier);
        }
    }

    public function test_les_formulaires_portent_le_jeton_csrf(): void
    {
        foreach ($this->fichiersPhpEtVues() as $fichier) {
            $contenu = (string) file_get_contents($fichier);

            // Chaque formulaire POST d'une vue a son @csrf.
            $this->assertSame(preg_match_all('/<form[^>]+method="post"/i', $contenu), preg_match_all('/@csrf/', $contenu), $fichier);
        }
    }

    public function test_les_declarations_sont_conformes(): void
    {
        $bundle = new TimeclockBundle;

        $this->assertSame(['timeclock' => ['clock', 'view', 'manage']], $bundle->permissions());
        $this->assertContains($bundle->widgets()[0]->permission, self::PERMISSIONS);

        // Une entrée par permission d'accès : un gérant sans `clock` atteint quand même la gestion.
        $this->assertSame(['timeclock.clock', 'timeclock.view'], array_map(fn ($entree) => $entree->permission, $bundle->navigation()));
        $this->assertSame(['index', 'manage'], array_map(fn ($entree) => $entree->route, $bundle->navigation()));

        foreach ($bundle->navigation() as $entree) {
            $this->assertContains($entree->permission, self::PERMISSIONS);
            $this->assertArrayHasKey($entree->libelle, $this->langue('fr'));
        }
        $this->assertFileExists(self::RACINE.'/resources/views/'.str_replace('.', '/', $bundle->widgets()[0]->vue).'.blade.php');

        $fournisseurs = $bundle->fournisseursPointages();
        $this->assertCount(1, $fournisseurs);
        $this->assertInstanceOf(FournisseurTimeclock::class, $fournisseurs[0]);

        // Rien d'autre que ce que le bundle apporte.
        $this->assertSame([], $bundle->typesNotification());
        $this->assertSame([], $bundle->typesDeDemande());
        $this->assertSame([], $bundle->fournisseursAbsences());
        $this->assertSame([], $bundle->fournisseursVentes());
        $this->assertSame([], $bundle->tachesCron());
        $this->assertSame([], $bundle->sectionsProfil());
        $this->assertSame([], $bundle->fonctionsMagasin());
        $this->assertSame([], $bundle->ecouteurs());
        $this->assertSame([], $bundle->evenementsWebhook());
        $this->assertNull($bundle->routesApi());
        $this->assertInstanceOf(Bundle::class, $bundle);
    }

    public function test_les_trois_langues_ont_les_memes_cles_et_les_memes_parametres(): void
    {
        $fr = $this->langue('fr');

        foreach (['en', 'ja'] as $code) {
            $autre = $this->langue($code);
            $this->assertSame(array_keys($fr), array_keys($autre), "clés de {$code}");

            foreach ($fr as $cle => $texte) {
                preg_match_all('/:[a-z]+/', $texte, $attendus);
                preg_match_all('/:[a-z]+/', $autre[$cle], $obtenus);
                $this->assertEqualsCanonicalizing(array_unique($attendus[0]), array_unique($obtenus[0]), "paramètres de {$cle} en {$code}");
                $this->assertNotSame('', trim($autre[$cle]), "{$cle} vide en {$code}");
            }
        }
    }

    public function test_toute_cle_utilisee_existe(): void
    {
        $fr = $this->langue('fr');

        foreach ($this->fichiersPhpEtVues() as $source) {
            preg_match_all("/'(timeclock\\.[a-z_]+|permissions\\.category\\.timeclock)'/", (string) file_get_contents($source), $trouvees);

            foreach ($trouvees[1] as $cle) {
                // Les permissions (timeclock.clock...) ne sont pas des clés de langue ; `action_` est complété à l'exécution.
                if (in_array($cle, [...self::PERMISSIONS, 'timeclock.action_'], true)) {
                    continue;
                }

                $this->assertArrayHasKey($cle, $fr, "{$cle} utilisée dans ".basename($source));
            }
        }

        foreach (['permissions.category.timeclock', 'timeclock.action_correction', 'timeclock.action_suppression'] as $cle) {
            $this->assertArrayHasKey($cle, $fr);
        }
    }

    /** @return array<string, string> */
    private function langue(string $code): array
    {
        /** @var array<string, string> $textes */
        $textes = json_decode((string) file_get_contents(self::RACINE."/lang/{$code}.json"), true, flags: JSON_THROW_ON_ERROR);

        return $textes;
    }
}
