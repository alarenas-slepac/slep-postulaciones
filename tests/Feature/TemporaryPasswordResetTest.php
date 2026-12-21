<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Mail\MailDelivery;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\IsolatedSecurityTestCase;

class TemporaryPasswordResetTest extends IsolatedSecurityTestCase
{
    private const MIGRATION = 'migrations/2026_12_21_150000_create_temporary_password_resets.php';
    private const TABLE = 'temporary_password_resets';
    private User $admin;
    private User $user;
    private string $issueUrl;
    private string $temporary;
    private string $newPassword;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['mail.from.address' => 'pruebas@example.test', 'whatsapp.enabled' => false]);
        foreach ([
            self::MIGRATION,
            'migrations/0001_01_01_000002_create_jobs_table.php',
            'migrations/2026_11_06_120000_create_sga_mail_jobs_table.php',
            'migrations/2026_03_20_110000_create_notification_dispatch_logs_table.php',
        ] as $file) {
            (require database_path($file))->up();
        }
        Schema::create('password_reset_tokens', function (Blueprint $t) {
            $t->string('email')->primary();
            $t->string('token');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('modules', function (Blueprint $t) {
            $t->id();
            $t->string('key');
        });

        $this->admin = $this->testUser(1, 3);
        $this->user = $this->testUser(2);
        $this->issueUrl = route('admin.users.temporary-password', $this->user);
        $this->temporary = Str::random(12).'&<*_>';
        $this->newPassword = Str::random(20);
    }

    private function issue(): void
    {
        $this->actingAs($this->admin)->post($this->issueUrl, [
            'password' => $this->temporary, 'password_confirmation' => $this->temporary,
            'email' => 'ignorar@example.test',
        ])->assertRedirect(route('admin.users.show', $this->user))->assertSessionHas('status')->assertSessionHasNoErrors();
        $this->actingAsGuest();
    }

    private function work(): void
    {
        app('queue.worker')->runNextJob(MailDelivery::CONNECTION, MailDelivery::QUEUE,
            new WorkerOptions(sleep: 0, maxTries: 0, timeout: 60));
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    private function link(): string
    {
        $this->work();
        $message = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $this->assertCount(1, $message->getTo());
        $this->assertSame($this->user->email, $message->getTo()[0]->getAddress());
        $this->assertSame([], $message->getCc());
        $this->assertSame([], $message->getBcc());
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$message->getHtmlBody());
        $this->assertSame($this->temporary, $dom->getElementsByTagName('code')->item(0)?->textContent);
        $url = $dom->getElementsByTagName('a')->item(0)->getAttribute('href');
        $this->assertStringContainsString('/clave-temporal/'.$this->user->id.'/', $url);
        $this->assertStringNotContainsString($this->temporary, $url);

        return $url;
    }

    private function inputs(array $changes = []): array
    {
        return $changes + [
            'current_password' => $this->temporary, 'password' => $this->newPassword,
            'password_confirmation' => $this->newPassword,
        ];
    }

    public function test_ficha_correo_cifrado_cambio_y_consumo_unico(): void
    {
        $this->actingAs($this->admin)->get(route('admin.users.show', $this->user))
            ->assertOk()->assertSee('Restablecer contraseña')->assertSee($this->issueUrl);
        $previous = $this->user->password;
        $oldLink = Password::broker()->createToken($this->user);
        $this->issue();
        $this->assertSame($previous, $this->user->fresh()->password);
        $this->assertTrue(Hash::check($this->temporary, DB::table(self::TABLE)->sole()->password_hash));
        foreach ([self::TABLE, 'notification_dispatch_logs', 'mail_jobs'] as $table) {
            $this->assertStringNotContainsString($this->temporary, serialize(DB::table($table)->sole()));
        }
        $this->assertDatabaseHas('notification_dispatch_logs', [
            'event_key' => 'auth.temporary_password', 'triggered_by_user_id' => $this->admin->id, 'status' => 'queued',
        ]);
        $link = $this->link();
        $this->assertDatabaseHas('notification_dispatch_logs', ['status' => 'sent']);
        $this->get($link)->assertOk()->assertSee('Clave temporal')->assertSee('Confirmar nueva contraseña')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Cache-Control', 'no-store, private')
            ->assertDontSee($this->temporary);
        $this->post('/login', ['login' => $this->user->email, 'password' => $this->temporary])->assertSessionHasErrors('login');
        $this->assertGuest();
        Event::fake([PasswordReset::class]);
        $this->post($link, $this->inputs())->assertRedirect(route('login'))->assertSessionHas('status');
        $updated = $this->user->fresh();
        $this->assertTrue(Hash::check($this->newPassword, $updated->password));
        $this->assertNotSame($this->user->remember_token, $updated->remember_token);
        $this->assertFalse(Password::broker()->tokenExists($updated, $oldLink));
        $this->assertDatabaseCount(self::TABLE, 0);
        $this->get($link)->assertGone()->assertDontSee('name="current_password"', false);
        $this->post($link, $this->inputs())->assertSessionHasErrors('current_password');
        $this->assertSame($updated->password, $this->user->fresh()->password);
        Event::assertDispatchedTimes(PasswordReset::class, 1);
        $this->post('/login', ['login' => $updated->email, 'password' => $this->newPassword])->assertRedirect();
        $this->assertAuthenticatedAs($updated);
    }

    public function test_solo_admin_verificado_en_contexto_admin_y_sin_suplantacion(): void
    {
        $this->postJson($this->issueUrl)->assertUnauthorized();
        $this->actingAs($this->user)->postJson($this->issueUrl)->assertForbidden();
        $this->get(route('admin.users.show', $this->user))->assertDontSee($this->issueUrl);
        DB::table('model_has_roles')->insert(['model_type' => User::class, 'model_id' => $this->admin->id, 'role_id' => 1]);
        $this->actingAs($this->admin->fresh())->withSession(['active_role' => 'postulante'])
            ->postJson($this->issueUrl)->assertForbidden();
        $this->withSession(['active_role' => 'admin', 'tutorial_postulante_impersonation' => ['impersonator_id' => 1]])
            ->postJson($this->issueUrl)->assertForbidden();
        $this->flushSession();
        $this->admin->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($this->admin)->postJson($this->issueUrl)->assertForbidden();
        $this->assertDatabaseCount(self::TABLE, 0);
        $this->assertDatabaseCount('mail_jobs', 0);
    }

    public function test_validacion_del_administrador_no_guarda_claves_en_la_sesion(): void
    {
        $this->actingAs($this->admin)->from(route('admin.users.show', $this->user));
        foreach (['corta', 'con espacios', str_repeat('a', 65), 'clave-de-prueba'] as $value) {
            $this->post($this->issueUrl, ['password' => $value, 'password_confirmation' => $value])
                ->assertSessionHasErrors('password')->assertSessionMissing('_old_input.password')
                ->assertSessionMissing('_old_input.password_confirmation');
        }
        $this->post($this->issueUrl, ['password' => $this->temporary, 'password_confirmation' => $this->newPassword])
            ->assertSessionHasErrors('password');
        $this->assertDatabaseCount('mail_jobs', 0);
        $this->assertDatabaseCount(self::TABLE, 0);
    }

    public function test_exige_clave_temporal_y_nueva_clave_distinta_y_confirmada_sin_filtrar_secretos(): void
    {
        $this->issue();
        $link = $this->link();
        $this->from($link);
        foreach ([
            [['current_password' => ''], 'current_password'],
            [['current_password' => Str::random(12)], 'current_password'],
            [['password' => 'corta', 'password_confirmation' => 'corta'], 'password'],
            [['password_confirmation' => Str::random(12)], 'password'],
            [['password' => $this->temporary, 'password_confirmation' => $this->temporary], 'password'],
        ] as [$changes, $field]) {
            $this->post($link, $this->inputs($changes))->assertSessionHasErrors($field)
                ->assertSessionMissing('_old_input.current_password')->assertSessionMissing('_old_input.password')
                ->assertSessionMissing('_old_input.password_confirmation');
        }
        $this->assertSame($this->user->password, $this->user->fresh()->password);
        $this->assertSame(1, DB::table(self::TABLE)->sole()->attempts);
        $this->get($link)->assertOk();
    }

    public function test_cinco_intentos_anulan_solo_ese_enlace_y_un_token_falso_no_consume_intentos(): void
    {
        $this->issue();
        $link = $this->link();
        $wrong = route('password.temporary.edit', [$this->user, Str::random(64)]);
        $this->post($wrong, $this->inputs())->assertSessionHasErrors('current_password');
        $this->assertSame(0, DB::table(self::TABLE)->sole()->attempts);
        for ($i = 0; $i < 5; $i++) {
            $this->post($link, $this->inputs(['current_password' => Str::random(12)]))->assertSessionHasErrors('current_password');
        }
        $this->assertDatabaseCount(self::TABLE, 0);
        $this->post($link, $this->inputs())->assertSessionHasErrors('current_password');
        $this->get($link)->assertGone();
        $this->assertSame($this->user->password, $this->user->fresh()->password);
    }

    public function test_reemision_invalida_enlaces_y_omite_mensajes_pendientes_sustituidos_o_vencidos(): void
    {
        $this->issue();
        $old = $this->link();
        $this->issue();
        $this->temporary = Str::random(16);
        $this->issue();
        $this->work();
        $this->assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
        $latest = $this->link();
        $this->get($old)->assertGone();
        $this->post($old, $this->inputs())->assertSessionHasErrors('current_password');
        $this->get($latest)->assertOk();
        $this->travel(60)->minutes();
        $this->get($latest)->assertGone();
        $this->post($latest, $this->inputs())->assertSessionHasErrors('current_password');
        $this->issue();
        $this->travel(61)->minutes();
        $this->work();
        $this->assertCount(2, Mail::mailer()->getSymfonyTransport()->messages());
        $this->assertSame(2, DB::table('notification_dispatch_logs')->where('status', 'suppressed')->count());
        $this->assertSame($this->user->password, $this->user->fresh()->password);
    }

    public function test_el_enlace_no_es_intercambiable_con_recuperacion_normal_ni_con_otra_cuenta(): void
    {
        $this->issue();
        $link = $this->link();
        $token = basename($link);
        $this->post(route('password.store'), ['token' => $token, 'email' => $this->user->email] + $this->inputs())
            ->assertSessionHasErrors('email');
        $this->get(route('password.temporary.edit', [$this->admin, $token]))->assertGone();
        $this->actingAs($this->admin)->get($link)->assertSee('otra cuenta')->assertDontSee('name="current_password"', false);
        $this->post($link, $this->inputs())->assertForbidden();
        $this->actingAsGuest();
        $regular = Password::broker()->createToken($this->user);
        $this->post(route('password.store'), ['token' => $regular, 'email' => $this->user->email] + $this->inputs())
            ->assertRedirect(route('login'));
        $this->get($link)->assertGone();
        $this->assertTrue(Hash::check($this->newPassword, $this->user->fresh()->password));
    }

    public function test_cambio_de_correo_o_baja_de_cuenta_impiden_entregar_el_aviso(): void
    {
        $this->issue();
        $this->user->update(['email' => 'actualizado@example.test']);
        $this->work();
        $this->issue();
        $this->user->delete();
        $this->work();
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_si_falla_el_encolado_se_conservan_el_enlace_anterior_y_la_cuenta(): void
    {
        $this->issue();
        $link = $this->link();
        Schema::rename('mail_jobs', 'mail_jobs_offline');
        $this->actingAs($this->admin)->post($this->issueUrl, [
            'password' => $this->temporary, 'password_confirmation' => $this->temporary,
        ])->assertSessionHasErrors('password')->assertSessionMissing('_old_input.password');
        $this->assertDatabaseCount('notification_dispatch_logs', 1);
        $this->actingAsGuest()->get($link)->assertOk();
        $this->assertSame($this->user->password, $this->user->fresh()->password);
    }

    public function test_no_se_escribe_la_clave_en_logs_ni_por_respaldo_ni_por_cambio_de_transporte(): void
    {
        $this->issue();
        config(['mail.default' => 'log']);
        $this->work();
        $this->assertDatabaseHas('notification_dispatch_logs', ['status' => 'suppressed']);
        config(['mail.default' => 'failover']);
        $this->actingAs($this->admin)->post($this->issueUrl, [
            'password' => $this->temporary, 'password_confirmation' => $this->temporary,
        ])->assertSessionHasErrors('password');
        $this->assertDatabaseCount('mail_jobs', 0);
    }

    public function test_la_propia_cuenta_puede_completar_el_cambio_y_se_cierran_sus_sesiones(): void
    {
        $this->issue();
        $link = $this->link();
        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity');
        });
        foreach ([$this->admin, $this->user, $this->user] as $account) {
            DB::table('sessions')->insert([
                'id' => Str::random(40), 'user_id' => $account->id, 'payload' => '', 'last_activity' => time(),
            ]);
        }
        config(['session.driver' => 'database', 'session.connection' => 'sqlite', 'session.table' => 'sessions']);
        $this->actingAs($this->user)->post($link, $this->inputs())->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame($this->admin->id, DB::table('sessions')->whereNotNull('user_id')->sole()->user_id);
        $this->assertTrue(Hash::check($this->newPassword, $this->user->fresh()->password));
    }

    public function test_migracion_repetible_y_ddl_mysql_unico_con_identificadores_cortos(): void
    {
        $this->issue();
        $migration = require database_path(self::MIGRATION);
        $migration->up();
        $this->assertDatabaseCount(self::TABLE, 1);
        $mysql = new MySqlConnection(null, 'sga_pruebas', 'sga_', ['driver' => 'mysql', 'prefix_indexes' => true]);
        $mysql->useDefaultSchemaGrammar();
        Schema::shouldReceive('hasTable')->with(self::TABLE)->andReturn(false);
        Schema::shouldReceive('create')->once()->andReturnUsing(function ($name, $definition) use ($mysql) {
            $table = new Blueprint($mysql, $name);
            $table->create();
            $definition($table);
            $sql = $table->toSql();
            $this->assertCount(1, $sql);
            $this->assertStringContainsString('sga_'.self::TABLE, $sql[0]);
            $this->assertMatchesRegularExpression('/primary key\s*\(\x60user_id\x60\)/i', $sql[0]);
            preg_match_all('/\x60([^\x60]+)\x60/', $sql[0], $matches);
            foreach ($matches[1] as $identifier) {
                $this->assertLessThanOrEqual(64, strlen($identifier));
            }
        });
        $migration->up();
    }
}
