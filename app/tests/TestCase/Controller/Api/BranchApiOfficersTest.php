<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Model\Entity\ServicePrincipal;
use App\Model\Entity\ServicePrincipalToken;
use App\Model\Table\AppSettingsTable;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Cache\Cache;

/**
 * The branch API adds current officers directly, and only while the Officers module is on.
 */
class BranchApiOfficersTest extends HttpIntegrationTestCase
{
    protected function tearDown(): void
    {
        parent::tearDown();
        Cache::clear('default');
        AppSettingsTable::clearRequestCaches();
    }

    public function testBranchDetailIncludesOfficersWhileTheModuleIsOn(): void
    {
        $branch = $this->getTableLocator()->get('Branches')->get(self::TEST_BRANCH_LOCAL_ID);

        $this->apiGet('/api/v1/branches/' . $branch->public_id, $this->adminApiToken());

        $this->assertResponseOk();
        $this->assertArrayHasKey('officers', $this->json()['data']);
    }

    public function testBranchDetailOmitsOfficersWhileTheModuleIsOff(): void
    {
        $branch = $this->getTableLocator()->get('Branches')->get(self::TEST_BRANCH_LOCAL_ID);
        $token = $this->adminApiToken();
        $settings = $this->getTableLocator()->get('AppSettings');
        $this->assertInstanceOf(AppSettingsTable::class, $settings);
        $settings->setAppSetting('Plugin.Officers.Active', 'no', null, true);
        AppSettingsTable::clearRequestCaches();

        $this->apiGet('/api/v1/branches/' . $branch->public_id, $token);

        $this->assertResponseOk();
        $data = $this->json()['data'];
        $this->assertSame($branch->public_id, $data['id'] ?? $data['public_id'] ?? null);
        $this->assertArrayNotHasKey('officers', $data);
    }

    /**
     * Create a service principal holding the administrator role and return a bearer token for it.
     */
    private function adminApiToken(): string
    {
        $principals = $this->getTableLocator()->get('ServicePrincipals');
        $principal = $principals->newEmptyEntity();
        $principal->name = 'Branch API test principal ' . bin2hex(random_bytes(4));
        $principal->client_id = ServicePrincipal::generateClientId();
        $principal->client_secret_hash = password_hash('synthetic-client-secret', PASSWORD_DEFAULT);
        $principal->is_active = true;
        $principals->saveOrFail($principal);

        $roles = $this->getTableLocator()->get('ServicePrincipalRoles');
        $roles->saveOrFail($roles->newEntity([
            'service_principal_id' => $principal->id,
            'role_id' => self::ADMIN_ROLE_ID,
            'start_on' => '2000-01-01',
            'approver_id' => self::ADMIN_MEMBER_ID,
            'entity_type' => 'Direct Grant',
        ]));

        $token = ServicePrincipalToken::generateToken();
        $tokens = $this->getTableLocator()->get('ServicePrincipalTokens');
        $entity = $tokens->newEmptyEntity();
        $entity->service_principal_id = $principal->id;
        $entity->token_hash = ServicePrincipalToken::hashToken($token);
        $entity->name = 'Branch API regression';
        $tokens->saveOrFail($entity);
        Cache::clearGroup('security');

        return $token;
    }

    private function apiGet(string $url, string $token): void
    {
        $this->configRequest(['headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json']]);
        $this->get($url);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        return json_decode((string)$this->_response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
