<?php

declare(strict_types=1);

namespace Kintai\Bundles\Timeclock\Tests;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Log\Logger as IlluminateLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;
use Monolog\Handler\TestHandler;
use Monolog\Logger as MonologLogger;
use PHPUnit\Framework\TestCase as BaseTestCase;
use ReflectionProperty;

/**
 * Mini-conteneur Illuminate : traducteur (langues du bundle) et base SQLite en mémoire avec les migrations du bundle,
 * plus les tables `users`, `stores`, `role_assignments` et `role_permissions` du noyau (colonnes réelles utiles au
 * bundle) : le bundle y lit sans que l'application complète soit chargée.
 */
abstract class TestCase extends BaseTestCase
{
    protected Capsule $capsule;

    /** Journal en mémoire (avertissements du bundle). */
    protected TestHandler $journal;

    protected function setUp(): void
    {
        parent::setUp();

        $conteneur = new Container;
        Container::setInstance($conteneur);

        $chargeur = new FileLoader(new Filesystem, dirname(__DIR__).'/lang');
        $chargeur->addJsonPath(dirname(__DIR__).'/lang');
        $conteneur->instance('translator', new Translator($chargeur, 'fr'));

        // `ValidationException::withMessages` s'appuie sur la fabrique de validateurs du conteneur.
        $conteneur->instance('validator', new ValidationFactory($conteneur->make('translator'), $conteneur));

        $this->capsule = new Capsule($conteneur);
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->capsule->setAsGlobal();
        $conteneur->instance('db', $this->capsule->getDatabaseManager());
        // Sans gestionnaire de transactions, `DB::transaction` ne fonctionne pas dans ce mini-conteneur.
        $conteneur->instance('db.transactions', new DatabaseTransactionsManager);
        $conteneur->instance('db.schema', $this->capsule->getConnection()->getSchemaBuilder());

        Facade::clearResolvedInstances();
        // `setFacadeApplication` exige le contrat `Application` du framework complet ; un simple conteneur suffit aux façades.
        (new ReflectionProperty(Facade::class, 'app'))->setValue(null, $conteneur);

        $this->journal = new TestHandler;
        $conteneur->instance('log', new IlluminateLogger(new MonologLogger('test', [$this->journal])));

        $this->tablesDuNoyau();

        foreach (glob(dirname(__DIR__).'/database/migrations/*.php') ?: [] as $migration) {
            (require $migration)->up();
        }
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);

        parent::tearDown();
    }

    protected function langue(string $code): void
    {
        Container::getInstance()->make('translator')->setLocale($code);
    }

    /** Colonnes du noyau (database/migrations/tenant : users, stores, rôles) utiles au bundle. */
    private function tablesDuNoyau(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('nom');
            $table->boolean('actif')->default(true);
        });

        Schema::create('store_user', function (Blueprint $table) {
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id');
            $table->boolean('actif')->default(true);
        });

        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('nom');
            $table->string('fuseau', 64);
            $table->boolean('actif')->default(true);
            $table->softDeletes();
        });

        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('user_id');
            $table->dateTime('debut_utc');
            $table->dateTime('fin_utc');
            $table->date('date_locale');
            $table->softDeletes();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('cle');
        });

        Schema::create('role_assignments', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('store_id')->nullable();
        });
    }

    /** Shift planifié (instants UTC « Y-m-d H:i:s »). */
    protected function shift(int $id, int $userId, int $storeId, string $debutUtc, string $finUtc, ?string $supprimeLe = null): void
    {
        DB::table('shifts')->insert([
            'id' => $id, 'store_id' => $storeId, 'user_id' => $userId, 'debut_utc' => $debutUtc, 'fin_utc' => $finUtc,
            'date_locale' => substr($debutUtc, 0, 10), 'deleted_at' => $supprimeLe,
        ]);
    }

    /** Pointage existant (instants UTC « Y-m-d H:i:s »), ouvert si `$finUtc` est nul. */
    protected function pointage(int $id, int $userId, int $storeId, string $debutUtc, ?string $finUtc = null, ?int $shiftId = null): void
    {
        DB::table('timeclock_pointages')->insert([
            'id' => $id, 'user_id' => $userId, 'store_id' => $storeId, 'shift_id' => $shiftId, 'debut_utc' => $debutUtc,
            'fin_utc' => $finUtc, 'date_locale' => substr($debutUtc, 0, 10), 'ouvert_pour' => $finUtc === null ? $userId : null,
        ]);
    }

    protected function utilisateur(int $id, string $nom, bool $actif = true): void
    {
        DB::table('users')->insert(['id' => $id, 'nom' => $nom, 'actif' => $actif]);
    }

    /** Rattache un utilisateur à un magasin (appartenance `store_user`). */
    protected function affecter(int $userId, int $storeId, bool $actif = true): void
    {
        DB::table('store_user')->insert(['store_id' => $storeId, 'user_id' => $userId, 'actif' => $actif]);
    }

    protected function magasin(int $id, string $fuseau = 'Europe/Paris', ?string $supprimeLe = null): void
    {
        DB::table('stores')->insert(['id' => $id, 'nom' => "Magasin {$id}", 'fuseau' => $fuseau, 'deleted_at' => $supprimeLe]);
    }

    /**
     * Donne des permissions à un utilisateur par un rôle sur mesure : global (`$magasinId` nul) ou propre à un magasin.
     *
     * @param  list<string>  $cles
     */
    protected function droits(int $userId, array $cles, ?int $magasinId = null): void
    {
        $roleId = (int) DB::table('role_permissions')->max('role_id') + 1;

        foreach ($cles as $cle) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'cle' => $cle]);
        }

        DB::table('role_assignments')->insert(['user_id' => $userId, 'role_id' => $roleId, 'store_id' => $magasinId]);
    }
}
