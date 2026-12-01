<?php

namespace Tests\Feature;

use App\Models\Fakultas;
use App\Models\ProgramStudi;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StatelessApiTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_AUDIT_URL = 'http://127.0.0.1:8001';

    private const TEST_AUDIT_KEY = 'stateless-api-audit-key';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.audit.enabled' => true,
            'services.audit.base_url' => self::TEST_AUDIT_URL,
            'services.audit.api_key' => self::TEST_AUDIT_KEY,
            'services.audit.timeout' => 1.5,
        ]);

        Http::fake([
            self::TEST_AUDIT_URL.'/api/v1/events' => Http::response(['message' => 'recorded'], 201),
            '*' => Http::response(['data' => []], 200),
        ]);
    }

    /**
     * Buat pasangan pengguna uji secara idempoten.
     *
     * @return array{mahasiswa: User, dosen: User}
     */
    private function createTestUsers(): array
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
            ['username' => '2421400401'],
            [
                'role_id' => $roleMahasiswa->id,
                'identifier' => '2421400401',
                'name' => 'Mahasiswa API Satu',
                'nama_lengkap' => 'Mahasiswa API Satu',
                'role_name' => 'mahasiswa',
                'unit' => 'Fakultas Teknik',
                'email_kampus' => '2421400401@mahasiswa.kampus.ac.id',
                'password' => Hash::make('ApiPass#2026'),
                'status_akun' => 'Aktif',
                'nim' => '2421400401',
                'tahun_angkatan' => 2024,
                'prodi_id' => $prodi->id,
                'fakultas_id' => $fakultas->id,
            ]
        );

        $dosen = User::firstOrCreate(
            ['username' => '0701018701'],
            [
                'role_id' => $roleDosen->id,
                'identifier' => '0701018701',
                'name' => 'Dr. Dosen API, M.Kom.',
                'nama_lengkap' => 'Dr. Dosen API, M.Kom.',
                'role_name' => 'dosen',
                'unit' => 'Fakultas Teknik',
                'email_kampus' => '0701018701@dosen.kampus.ac.id',
                'password' => Hash::make('DosenPass#2026'),
                'status_akun' => 'Aktif',
                'nidn_nip' => '0701018701',
                'jabatan_akademik' => 'Lektor',
                'prodi_id' => $prodi->id,
                'fakultas_id' => $fakultas->id,
            ]
        );

        return compact('mahasiswa', 'dosen');
    }

    public function test_unauthenticated_requests_to_me_and_contacts_return_401_json_not_redirect(): void
    {
        // Tanpa header Accept: application/json sekalipun, /api/v1/* wajib mengembalikan 401 JSON (bukan 302)
        $meWithoutAccept = $this->get('/api/v1/me');
        $meWithoutAccept->assertStatus(401)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);

        $contactsJson = $this->getJson('/api/v1/contacts');
        $contactsJson->assertStatus(401)
            ->assertJsonStructure(['message']);
    }

    public function test_valid_token_login_returns_bearer_token_and_invalid_credentials_return_401(): void
    {
        ['mahasiswa' => $mahasiswa] = $this->createTestUsers();

        $invalidResponse = $this->postJson('/api/v1/auth/token', [
            'username' => $mahasiswa->username,
            'password' => 'SandiSalah123',
            'device_name' => 'phpunit-client',
        ]);

        $invalidResponse->assertStatus(401)
            ->assertJsonStructure(['message']);

        $validResponse = $this->postJson('/api/v1/auth/token', [
            'username' => $mahasiswa->username,
            'password' => 'ApiPass#2026',
            'device_name' => 'phpunit-client',
        ]);

        $validResponse->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.identifier', '2421400401')
            ->assertJsonPath('user.role', 'Mahasiswa')
            ->assertJsonStructure([
                'token_type',
                'access_token',
                'user' => [
                    'identifier',
                    'username',
                    'nama_lengkap',
                    'role',
                    'identity_badge',
                ],
            ]);

        $this->assertNotEmpty($validResponse->json('access_token'));
    }

    public function test_authenticated_bearer_token_can_access_me_and_contacts_without_web_session(): void
    {
        ['mahasiswa' => $mahasiswa] = $this->createTestUsers();
        $token = $mahasiswa->createToken('stateless-cli')->plainTextToken;

        $meResponse = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/me');

        $meResponse->assertOk()
            ->assertJsonPath('user.identifier', '2421400401')
            ->assertJsonPath('user.nama_lengkap', 'Mahasiswa API Satu');

        $contactsResponse = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/contacts?filter=Dosen&page=1');

        $contactsResponse->assertOk()
            ->assertJsonPath('filter', 'Dosen')
            ->assertJsonPath('page', 1)
            ->assertJsonStructure([
                'filter',
                'q',
                'page',
                'per_page',
                'total',
                'has_more',
                'data',
            ]);
    }

    public function test_send_and_fetch_dm_via_bearer_token_succeeds_and_audits_metadata_without_leaking_body(): void
    {
        ['mahasiswa' => $mahasiswa, 'dosen' => $dosen] = $this->createTestUsers();
        $token = $mahasiswa->createToken('mobile-app')->plainTextToken;

        $secretMessage = 'PESAN_RAHASIA_API_SANCTUM_TIDAK_BOLEH_MASUK_AUDIT_8899';

        $sendResponse = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/messages/'.$dosen->identifier, [
                'message' => $secretMessage,
            ]);

        $sendResponse->assertCreated()
            ->assertJsonPath('status', 'sent')
            ->assertJsonPath('data.sender_identifier', '2421400401')
            ->assertJsonPath('data.body', $secretMessage);

        $historyResponse = $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/messages/'.$dosen->identifier);

        $historyResponse->assertOk()
            ->assertJsonPath('receiver_id', $dosen->identifier)
            ->assertJsonPath('channel_type', 'dm')
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.body', $secretMessage);

        Http::assertSent(function (HttpClientRequest $request) use ($secretMessage): bool {
            if ($request->url() !== self::TEST_AUDIT_URL.'/api/v1/events') {
                return false;
            }

            $payload = $request->data();
            if (($payload['event_type'] ?? '') !== 'chat.dm_sent') {
                return false;
            }

            $this->assertStringNotContainsString($secretMessage, $request->body());
            $this->assertArrayNotHasKey('message', $payload);
            $this->assertArrayNotHasKey('body', $payload);

            return $request->hasHeader('X-Service-Key', self::TEST_AUDIT_KEY)
                && ($payload['actor_identifier'] ?? '') === '2421400401'
                && ($payload['target_identifier'] ?? '') === '0701018701'
                && ($payload['channel_type'] ?? '') === 'dm';
        });
    }

    public function test_logout_revokes_current_token_and_subsequent_request_with_same_token_returns_401(): void
    {
        ['mahasiswa' => $mahasiswa] = $this->createTestUsers();

        $loginResponse = $this->postJson('/api/v1/auth/token', [
            'username' => $mahasiswa->username,
            'password' => 'ApiPass#2026',
            'device_name' => 'tablet-demo',
        ]);

        $token = (string) $loginResponse->json('access_token');
        $this->assertNotEmpty($token);

        // Pastikan token aktif sebelum logout
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/me')
            ->assertOk();

        // Logout mencabut token saat ini
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJsonPath('message', 'Token akses berhasil dicabut.');

        $this->assertDatabaseCount('personal_access_tokens', 0);

        // Pemakaian ulang token yang sudah dicabut langsung ditolak 401 Unauthorized
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/me')
            ->assertStatus(401);
    }
}
