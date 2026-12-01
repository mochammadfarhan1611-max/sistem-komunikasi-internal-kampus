<?php

namespace Tests\Feature;

use App\Models\Fakultas;
use App\Models\Message;
use App\Models\ProgramStudi;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Buat pengguna uji secara idempoten mengikuti pola skema SSO.
     *
     * @return array{mahasiswaSatu: User, mahasiswaDua: User, dosen: User}
     */
    private function createTestUsers(): array
    {
        Http::fake(['*' => Http::response(['data' => []], 200)]);

        $roleMahasiswa = Role::firstOrCreate(
            ['nama_role' => 'Mahasiswa'],
            ['deskripsi' => 'Mahasiswa aktif']
        );

        $roleDosen = Role::firstOrCreate(
            ['nama_role' => 'Dosen'],
            ['deskripsi' => 'Dosen pengampu']
        );

        $fakultas = Fakultas::firstOrCreate(
            ['kode_fakultas' => 'FT'],
            ['nama_fakultas' => 'Fakultas Teknik']
        );

        $prodi = ProgramStudi::firstOrCreate(
            ['kode_prodi' => 'TI'],
            [
                'fakultas_id' => $fakultas->id,
                'nama_prodi' => 'Teknik Informatika',
            ]
        );

        $mahasiswaSatu = User::firstOrCreate(
            ['username' => '2421400201'],
            [
                'role_id' => $roleMahasiswa->id,
                'identifier' => '2421400201',
                'name' => 'Mahasiswa Uji Satu',
                'nama_lengkap' => 'Mahasiswa Uji Satu',
                'role_name' => 'mahasiswa',
                'unit' => 'Fakultas Teknik',
                'email_kampus' => '2421400201@mahasiswa.kampus.ac.id',
                'password' => Hash::make('password'),
                'status_akun' => 'Aktif',
                'nim' => '2421400201',
                'tahun_angkatan' => 2024,
                'prodi_id' => $prodi->id,
                'fakultas_id' => $fakultas->id,
            ]
        );

        $mahasiswaDua = User::firstOrCreate(
            ['username' => '2421400202'],
            [
                'role_id' => $roleMahasiswa->id,
                'identifier' => '2421400202',
                'name' => 'Mahasiswa Uji Dua',
                'nama_lengkap' => 'Mahasiswa Uji Dua',
                'role_name' => 'mahasiswa',
                'unit' => 'Fakultas Teknik',
                'email_kampus' => '2421400202@mahasiswa.kampus.ac.id',
                'password' => Hash::make('password'),
                'status_akun' => 'Aktif',
                'nim' => '2421400202',
                'tahun_angkatan' => 2024,
                'prodi_id' => $prodi->id,
                'fakultas_id' => $fakultas->id,
            ]
        );

        $dosen = User::firstOrCreate(
            ['username' => '0701018599'],
            [
                'role_id' => $roleDosen->id,
                'identifier' => '0701018599',
                'name' => 'Dr. Dosen Uji, M.Kom.',
                'nama_lengkap' => 'Dr. Dosen Uji, M.Kom.',
                'role_name' => 'dosen',
                'unit' => 'Fakultas Teknik',
                'email_kampus' => '0701018599@dosen.kampus.ac.id',
                'password' => Hash::make('password'),
                'status_akun' => 'Aktif',
                'nidn_nip' => '0701018599',
                'jabatan_akademik' => 'Lektor',
                'prodi_id' => $prodi->id,
                'fakultas_id' => $fakultas->id,
            ]
        );

        return compact('mahasiswaSatu', 'mahasiswaDua', 'dosen');
    }

    /**
     * Bangun sesi SSO untuk pengguna uji.
     *
     * @return array<string, mixed>
     */
    private function ssoSessionFor(User $user): array
    {
        $user->loadMissing(['role', 'fakultas', 'prodi']);
        $identifier = (string) ($user->identifier ?: $user->username);

        return [
            'sso_user' => [
                'identifier' => $identifier,
                'username' => (string) $user->username,
                'nim' => $user->nim,
                'nidn_nip' => $user->nidn_nip,
                'name' => (string) $user->nama_lengkap,
                'nama_lengkap' => (string) $user->nama_lengkap,
                'role' => $user->roleName(),
                'prodi' => $user->prodi?->nama_prodi ?? 'Teknik Informatika',
                'fakultas' => $user->fakultas?->nama_fakultas ?? 'Fakultas Teknik',
                'unit' => (string) ($user->unit ?: 'Fakultas Teknik'),
                'tahun_angkatan' => $user->tahun_angkatan,
                'email_kampus' => $user->email_kampus,
                'status_akun' => (string) ($user->status_akun ?: 'Aktif'),
            ],
            'krs_synced' => true,
        ];
    }

    public function test_sending_dm_beyond_twenty_per_minute_returns_429_json_with_retry_after(): void
    {
        ['mahasiswaSatu' => $pengirim, 'dosen' => $penerima] = $this->createTestUsers();
        $session = $this->ssoSessionFor($pengirim);

        for ($i = 1; $i <= 20; $i++) {
            $okResponse = $this->actingAs($pengirim)
                ->withSession($session)
                ->postJson(route('chat.send', $penerima->identifier), [
                    'body' => "Pesan ke-{$i}",
                ]);

            $okResponse->assertCreated();
        }

        $throttledResponse = $this->actingAs($pengirim)
            ->withSession($session)
            ->postJson(route('chat.send', $penerima->identifier), [
                'body' => 'Pesan ke-21 yang melampaui batas',
            ]);

        $throttledResponse->assertStatus(429)
            ->assertJsonStructure([
                'message',
                'retry_after',
            ]);

        $this->assertGreaterThanOrEqual(1, (int) $throttledResponse->json('retry_after'));
        $this->assertSame(
            20,
            Message::where('sender_identifier', $pengirim->identifier)->count()
        );
    }

    public function test_failed_login_attempts_beyond_five_per_minute_are_throttled(): void
    {
        ['mahasiswaSatu' => $mahasiswa] = $this->createTestUsers();

        for ($i = 1; $i <= 5; $i++) {
            $attempt = $this->from('/login')->post(route('login.submit'), [
                'username' => $mahasiswa->username,
                'password' => 'kata-sandi-salah',
            ]);

            $attempt->assertRedirect('/login');
            $attempt->assertSessionHasErrors('username');
        }

        // Percobaan ke-6 (web form) terkena throttle redirect dengan error pada field username
        $throttledWeb = $this->from('/login')->post(route('login.submit'), [
            'username' => $mahasiswa->username,
            'password' => 'kata-sandi-salah',
        ]);

        $throttledWeb->assertRedirect('/login');
        $throttledWeb->assertSessionHasErrors('username');
        $this->assertStringContainsString(
            'Terlalu banyak percobaan masuk',
            (string) session('errors')->first('username')
        );

        // Percobaan ke-7 (JSON) mengembalikan HTTP 429 beserta message & retry_after
        $throttledJson = $this->postJson(route('login.submit'), [
            'username' => $mahasiswa->username,
            'password' => 'kata-sandi-salah',
        ]);

        $throttledJson->assertStatus(429)
            ->assertJsonStructure([
                'message',
                'retry_after',
            ]);
        $this->assertGreaterThanOrEqual(1, (int) $throttledJson->json('retry_after'));
    }

    public function test_different_users_do_not_block_each_others_chat_send_quota(): void
    {
        [
            'mahasiswaSatu' => $userA,
            'mahasiswaDua' => $userB,
            'dosen' => $dosen,
        ] = $this->createTestUsers();

        $sessionA = $this->ssoSessionFor($userA);
        $sessionB = $this->ssoSessionFor($userB);

        // Habiskan seluruh 20 kuota milik User A
        for ($i = 1; $i <= 20; $i++) {
            $this->actingAs($userA)
                ->withSession($sessionA)
                ->postJson(route('chat.send', $dosen->identifier), [
                    'body' => "Pesan User A #{$i}",
                ])
                ->assertCreated();
        }

        // Pastikan User A benar-benar sudah terkena throttle 429
        $this->actingAs($userA)
            ->withSession($sessionA)
            ->postJson(route('chat.send', $dosen->identifier), [
                'body' => 'Pesan User A #21',
            ])
            ->assertStatus(429);

        // Pada saat yang sama (dan dari IP yang sama), User B tetap berhasil mengirim pesan (201 Created)
        $responseUserB = $this->actingAs($userB)
            ->withSession($sessionB)
            ->postJson(route('chat.send', $dosen->identifier), [
                'body' => 'Halo Pak, ini pesan dari User B.',
            ]);

        $responseUserB->assertCreated()
            ->assertJsonPath('message.sender_id', $userB->identifier)
            ->assertJsonPath('message.body', 'Halo Pak, ini pesan dari User B.');
    }

    public function test_chat_search_exceeding_sixty_per_minute_returns_429_json(): void
    {
        ['mahasiswaSatu' => $mahasiswa] = $this->createTestUsers();
        $session = $this->ssoSessionFor($mahasiswa);

        for ($i = 1; $i <= 60; $i++) {
            $this->actingAs($mahasiswa)
                ->withSession($session)
                ->getJson(route('api.search', ['keyword' => 'Ahmad']))
                ->assertOk();
        }

        $this->actingAs($mahasiswa)
            ->withSession($session)
            ->getJson(route('api.search', ['keyword' => 'Ahmad']))
            ->assertStatus(429)
            ->assertJsonStructure([
                'message',
                'retry_after',
            ]);
    }
}
