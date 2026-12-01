<?php

namespace Tests\Feature;

use App\Models\Fakultas;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Message;
use App\Models\ProgramStudi;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuditIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_AUDIT_URL = 'http://127.0.0.1:8001';

    private const TEST_AUDIT_KEY = 'skik-test-audit-service-key';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.audit.enabled' => true,
            'services.audit.base_url' => self::TEST_AUDIT_URL,
            'services.audit.api_key' => self::TEST_AUDIT_KEY,
            'services.audit.timeout' => 1.5,
        ]);
    }

    /**
     * Buat pasangan mahasiswa & dosen secara idempoten untuk pengujian integrasi audit.
     *
     * @return array{mahasiswa: User, dosen: User}
     */
    private function createActors(): array
    {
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

        $mahasiswa = User::firstOrCreate(
            ['username' => '2421400301'],
            [
                'role_id' => $roleMahasiswa->id,
                'identifier' => '2421400301',
                'name' => 'Mahasiswa Audit Satu',
                'nama_lengkap' => 'Mahasiswa Audit Satu',
                'role_name' => 'mahasiswa',
                'unit' => 'Fakultas Teknik',
                'email_kampus' => '2421400301@mahasiswa.kampus.ac.id',
                'password' => Hash::make('RahasiaLogin#2026'),
                'status_akun' => 'Aktif',
                'nim' => '2421400301',
                'tahun_angkatan' => 2024,
                'prodi_id' => $prodi->id,
                'fakultas_id' => $fakultas->id,
            ]
        );

        $dosen = User::firstOrCreate(
            ['username' => '0701018601'],
            [
                'role_id' => $roleDosen->id,
                'identifier' => '0701018601',
                'name' => 'Dr. Dosen Audit, M.Kom.',
                'nama_lengkap' => 'Dr. Dosen Audit, M.Kom.',
                'role_name' => 'dosen',
                'unit' => 'Fakultas Teknik',
                'email_kampus' => '0701018601@dosen.kampus.ac.id',
                'password' => Hash::make('RahasiaDosen#2026'),
                'status_akun' => 'Aktif',
                'nidn_nip' => '0701018601',
                'jabatan_akademik' => 'Lektor',
                'prodi_id' => $prodi->id,
                'fakultas_id' => $fakultas->id,
            ]
        );

        return compact('mahasiswa', 'dosen');
    }

    public function test_login_and_dm_send_dispatch_audit_events_with_service_key_and_exclude_secret_chat_body(): void
    {
        Http::fake([
            self::TEST_AUDIT_URL.'/api/v1/events' => Http::response([
                'message' => 'Audit event recorded.',
            ], 201),
            '*' => Http::response(['data' => []], 200),
        ]);

        ['mahasiswa' => $mahasiswa, 'dosen' => $dosen] = $this->createActors();

        $loginResponse = $this->post(route('login.submit'), [
            'username' => $mahasiswa->username,
            'password' => 'RahasiaLogin#2026',
        ]);

        $loginResponse->assertRedirect(route('dashboard'));

        $secretChatText = 'RAHASIA_BIMBINGAN_BAB_5_TIDAK_BOLEH_BOCOR_KE_AUDIT';

        $dmResponse = $this->postJson(route('chat.send', $dosen->identifier), [
            'body' => $secretChatText,
        ]);

        $dmResponse->assertCreated();

        Http::assertSent(function (HttpClientRequest $request): bool {
            if ($request->url() !== self::TEST_AUDIT_URL.'/api/v1/events') {
                return false;
            }

            $data = $request->data();

            return $request->hasHeader('X-Service-Key', self::TEST_AUDIT_KEY)
                && ($data['event_type'] ?? null) === 'auth.login_success'
                && ($data['actor_identifier'] ?? null) === '2421400301'
                && ! str_contains($request->body(), 'RahasiaLogin#2026');
        });

        Http::assertSent(function (HttpClientRequest $request) use ($secretChatText): bool {
            if ($request->url() !== self::TEST_AUDIT_URL.'/api/v1/events') {
                return false;
            }

            $data = $request->data();
            if (($data['event_type'] ?? null) !== 'chat.dm_sent') {
                return false;
            }

            $this->assertStringNotContainsString($secretChatText, $request->body());
            $this->assertArrayNotHasKey('body', $data);
            $this->assertArrayNotHasKey('message', $data);
            $this->assertArrayNotHasKey('content', $data);

            return $request->hasHeader('X-Service-Key', self::TEST_AUDIT_KEY)
                && ($data['actor_identifier'] ?? null) === '2421400301'
                && ($data['target_identifier'] ?? null) === '0701018601'
                && ($data['channel_type'] ?? null) === 'dm'
                && ($data['is_reply'] ?? null) === false;
        });
    }

    public function test_group_message_and_failed_login_and_logout_send_metadata_without_sensitive_content(): void
    {
        Http::fake([
            self::TEST_AUDIT_URL.'/api/v1/events' => Http::response(['message' => 'ok'], 201),
            '*' => Http::response(['data' => []], 200),
        ]);

        ['mahasiswa' => $mahasiswa, 'dosen' => $dosen] = $this->createActors();

        // 1. Login gagal
        $this->from('/login')->post(route('login.submit'), [
            'username' => $mahasiswa->username,
            'password' => 'SandiSalahRahasia999',
        ])->assertRedirect('/login');

        // 2. Login sukses lalu kirim pesan ke Grup
        $this->post(route('login.submit'), [
            'username' => $mahasiswa->username,
            'password' => 'RahasiaLogin#2026',
        ])->assertRedirect(route('dashboard'));

        $group = Group::create([
            'name' => 'MK Microservices Architecture - Kelas A',
            'type' => 'kelas',
            'kode_tahun_akademik' => '20261',
            'creator_identifier' => $dosen->identifier,
        ]);

        GroupMember::create([
            'group_id' => $group->id,
            'user_identifier' => $dosen->identifier,
            'user_name' => $dosen->nama_lengkap,
            'role' => 'admin',
        ]);

        GroupMember::create([
            'group_id' => $group->id,
            'user_identifier' => $mahasiswa->identifier,
            'user_name' => $mahasiswa->nama_lengkap,
            'role' => 'member',
        ]);

        $secretGroupBody = 'DISKUSI_KELAS_INTERNAL_RAHASIA_7788';
        $this->postJson(route('chat.send', 'group_'.$group->id), [
            'body' => $secretGroupBody,
        ])->assertCreated();

        // 3. Logout
        $this->post(route('logout'))->assertRedirect(route('login'));

        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === self::TEST_AUDIT_URL.'/api/v1/events'
            && ($req->data()['event_type'] ?? '') === 'auth.login_failed'
            && ! str_contains($req->body(), 'SandiSalahRahasia999'));

        Http::assertSent(function (HttpClientRequest $req) use ($group, $secretGroupBody): bool {
            if ($req->url() !== self::TEST_AUDIT_URL.'/api/v1/events') {
                return false;
            }

            $data = $req->data();
            if (($data['event_type'] ?? '') !== 'chat.group_sent') {
                return false;
            }

            $this->assertStringNotContainsString($secretGroupBody, $req->body());

            return ($data['target_identifier'] ?? '') === 'group_'.$group->id
                && ($data['channel_type'] ?? '') === 'group';
        });

        Http::assertSent(fn (HttpClientRequest $req): bool => $req->url() === self::TEST_AUDIT_URL.'/api/v1/events'
            && ($req->data()['event_type'] ?? '') === 'auth.logout');
    }

    public function test_login_and_dm_send_remain_100_percent_functional_when_audit_service_is_down(): void
    {
        Http::fake([
            self::TEST_AUDIT_URL.'*' => function (): never {
                throw new ConnectionException('cURL error 7: Failed to connect to 127.0.0.1 port 8001: Connection refused');
            },
            '*' => Http::response(['data' => []], 200),
        ]);

        ['mahasiswa' => $mahasiswa, 'dosen' => $dosen] = $this->createActors();

        // Login tetap sukses 100% tanpa HTTP 500 meskipun service audit mati total
        $loginResponse = $this->post(route('login.submit'), [
            'username' => $mahasiswa->username,
            'password' => 'RahasiaLogin#2026',
        ]);

        $loginResponse->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($mahasiswa);

        // Pengiriman pesan DM tetap sukses 201 Created dan tersimpan di database lokal SKIK
        $dmResponse = $this->postJson(route('chat.send', $dosen->identifier), [
            'body' => 'Assalamualaikum Pak, pesan tetap terkirim walau service audit mati.',
        ]);

        $dmResponse->assertCreated()
            ->assertJsonPath('message.sender_id', $mahasiswa->identifier)
            ->assertJsonPath('message.body', 'Assalamualaikum Pak, pesan tetap terkirim walau service audit mati.');

        $this->assertDatabaseHas('messages', [
            'sender_identifier' => $mahasiswa->identifier,
            'receiver_identifier' => $dosen->identifier,
            'body' => 'Assalamualaikum Pak, pesan tetap terkirim walau service audit mati.',
        ]);
    }
}
