<?php

namespace Tests\Feature;

use App\Helpers\JwtHelper;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Instructors may edit an item's details from their catalog, but nothing else; admins may change everything. */
class InstructorItemEditTest extends TestCase
{
    use RefreshDatabase;

    private int $itemId;
    private int $pastryId;
    private User $instructor;

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            config(['app.api_encryption_key' => 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=']);
            putenv('API_ENCRYPTION_KEY=Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=');
        }
        $this->instructor = $this->user('instructor');
        $knives = DB::table('inventory_categories')->insertGetId(['name' => 'Knives', 'item_count' => 1, 'created_by' => $this->instructor->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->pastryId = DB::table('inventory_categories')->insertGetId(['name' => 'Pastry', 'item_count' => 0, 'created_by' => $this->instructor->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->itemId = DB::table('inventory_items')->insertGetId([
            'name' => 'Chef Knife', 'category' => 'Knives', 'category_id' => $knives, 'tools_or_equipment' => 'Tools',
            'quantity' => 10, 'created_by' => $this->instructor->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true]);
    }

    private function auth(User $user): array
    {
        $secret = env('JWT_SECRET', 'test-secret-key-that-is-long-enough-for-jwt');
        return ['Authorization' => 'Bearer ' . JwtHelper::sign(['userId' => $user->id], $secret)];
    }

    private function decrypt($response): array
    {
        $data = $response->json();
        $key = base64_decode(env('API_ENCRYPTION_KEY', 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE='));
        $plain = openssl_decrypt(
            base64_decode($data['payload']), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            base64_decode($data['iv']), base64_decode($data['tag'])
        );
        return json_decode($plain, true);
    }

    /** Mirrors the frontend: every mutating request body is AES-GCM encrypted. */
    private function encrypt(array $body): array
    {
        $key = base64_decode(env('API_ENCRYPTION_KEY', 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE='));
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode((object) $body), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        return [
            'payload' => base64_encode($cipher),
            'iv' => base64_encode($iv),
            'tag' => base64_encode($tag),
            'timestamp' => time(),
        ];
    }

    private function editAs(User $user, array $body)
    {
        return $this->withHeaders($this->auth($user))->patchJson("/api/inventory/items/{$this->itemId}", $this->encrypt($body));
    }

    public function test_instructor_can_edit_details(): void
    {
        $this->editAs($this->instructor, [
            'name' => 'Pastry Knife',
            'categoryId' => (string) $this->pastryId,
            'specification' => 'Serrated, 25 cm',
            'description' => 'For cakes and bread',
        ])->assertStatus(200);

        $row = DB::table('inventory_items')->find($this->itemId);
        $this->assertSame('Pastry Knife', $row->name);
        $this->assertSame($this->pastryId, (int) $row->category_id);
        $this->assertSame('Pastry', $row->category);
        $this->assertSame('Serrated, 25 cm', $row->specification);
        $this->assertSame('For cakes and bread', $row->description);
    }

    public function test_instructor_cannot_change_counts_or_settings(): void
    {
        foreach ([['quantity' => 3], ['archived' => true], ['maxQuantityPerRequest' => 1], ['name' => 'X', 'unitPrice' => 10]] as $body) {
            $this->editAs($this->instructor, $body)->assertStatus(403);
        }
        $row = DB::table('inventory_items')->find($this->itemId);
        $this->assertSame('Chef Knife', $row->name);
        $this->assertSame(10, (int) $row->quantity);
        $this->assertFalse((bool) $row->archived);
    }

    public function test_admin_can_change_counts_and_settings(): void
    {
        $this->editAs($this->user('admin'), ['name' => 'Paring Knife', 'maxQuantityPerRequest' => 2, 'quantity' => 8, 'adjustmentReason' => 'Recount'])->assertStatus(200);
        $row = DB::table('inventory_items')->find($this->itemId);
        $this->assertSame('Paring Knife', $row->name);
        $this->assertSame(2, (int) $row->max_quantity_per_request);
        $this->assertSame(8, (int) $row->quantity);
    }

    public function test_students_still_cannot_edit(): void
    {
        $this->editAs($this->user('student'), ['name' => 'X'])->assertStatus(403);
        $this->assertSame('Chef Knife', DB::table('inventory_items')->find($this->itemId)->name);
    }
}
