<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Category;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductQuickPhotoTest extends TestCase
{
    use RefreshDatabase;

    private const PRESET_ARROZ = 'platos-fuertes/arroz-marinero.jpg';

    private const PRESET_LIMONADA = 'bebidas/limonada-natural.jpg';

    private const PRESET_TORTA = 'postres/torta-de-chocolate.jpg';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    private function restaurant(string $name = 'Costa Azul'): Restaurant
    {
        $business = Business::query()->create([
            'name' => $name,
            'slug' => 'costa-azul-'.uniqid(),
            'type' => 'restaurant',
            'active' => true,
        ]);

        Subscription::query()->create([
            'business_id' => $business->id,
            'plan_name' => 'full',
            'billing_cycle' => 'monthly',
            'amount' => 0,
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addDays(30)->toDateString(),
            'status' => 'active',
        ]);

        return Restaurant::query()->create([
            'business_id' => $business->id,
            'status' => 'open',
            'delivery_paused' => false,
            'whatsapp' => '+573000000000',
            'phone' => '+573000000000',
            'whatsapp_config' => ['accepts_transfer' => true, 'accepts_cash' => true],
        ]);
    }

    private function user(Restaurant $restaurant, string $role): User
    {
        return User::query()->create([
            'business_id' => $restaurant->business_id,
            'name' => ucfirst($role),
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => 'secret-password',
            'pin_hash' => Hash::make('0000'),
            'role' => $role,
            'active' => true,
        ]);
    }

    private function actingAsUser(User $user): static
    {
        return $this->actingAs($user)->withSession([
            'pin_verified' => true,
            'pin_verified_at' => now()->timestamp,
        ]);
    }

    private function category(Restaurant $restaurant, string $name): Category
    {
        return Category::query()->create([
            'restaurant_id' => $restaurant->id,
            'name' => $name,
            'sort_order' => 0,
            'active' => true,
        ]);
    }

    private function product(Restaurant $restaurant, string $name = 'Plato base'): Product
    {
        return $restaurant->products()->create([
            'name' => $name,
            'price' => 10000,
            'prep_minutes' => 15,
            'available' => true,
            'is_available' => true,
            'is_sold_out' => false,
        ]);
    }

    private function presetContents(string $key): string
    {
        $path = public_path('images/presets/'.$key);

        $this->assertFileExists($path, 'El preset base debe existir para las pruebas.');

        return (string) file_get_contents($path);
    }

    private function validUpload(string $presetKey = self::PRESET_ARROZ, string $filename = 'foto.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($filename, $this->presetContents($presetKey));
    }

    private function assertUniformStoredImage(Restaurant $restaurant, Product $product): void
    {
        $this->assertNotNull($product->image_path, 'El producto debe tener imagen guardada.');
        $this->assertStringStartsWith('products/'.$restaurant->id.'/', $product->image_path);
        $this->assertTrue(Storage::disk('public')->exists($product->image_path));

        $dimensions = getimagesize(Storage::disk('public')->path($product->image_path));

        $this->assertNotFalse($dimensions);
        $this->assertSame(1200, $dimensions[0]);
        $this->assertSame(900, $dimensions[1]);
    }

    public function test_quick_photo_selects_a_preset_in_one_click_and_copies_it_to_product_storage(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $category = $this->category($restaurant, 'Platos fuertes');

        $this->actingAsUser($owner)
            ->post(route('restaurant.products.store'), [
                'name' => 'Arroz marinero',
                'price' => '28000',
                'prep_minutes' => 20,
                'category_id' => $category->id,
                'image_preset' => self::PRESET_ARROZ,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $product = Product::query()->where('name', 'Arroz marinero')->firstOrFail();

        $this->assertUniformStoredImage($restaurant, $product);
    }

    public function test_quick_photo_endpoint_updates_an_existing_product_photo(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $product = $this->product($restaurant);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.products.photo', $product), [
                'image_preset' => self::PRESET_LIMONADA,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertUniformStoredImage($restaurant, $product);

        $firstPath = $product->image_path;

        $this->actingAsUser($owner)
            ->patch(route('restaurant.products.photo', $product), [
                'image_preset' => self::PRESET_TORTA,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertNotSame($firstPath, $product->image_path);
        $this->assertFalse(Storage::disk('public')->exists($firstPath), 'La foto anterior debe reemplazarse.');
        $this->assertUniformStoredImage($restaurant, $product);
    }

    public function test_preset_endpoint_suggests_matching_images_first(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);

        $this->actingAsUser($owner)
            ->getJson(route('restaurant.products.photos', ['name' => 'Limonada natural', 'category' => 'Bebidas']))
            ->assertOk()
            ->assertJsonPath('data.0.key', self::PRESET_LIMONADA)
            ->assertJsonPath('meta.category', 'bebidas');

        $this->actingAsUser($owner)
            ->getJson(route('restaurant.products.photos', ['category' => 'Postres']))
            ->assertOk()
            ->assertJsonPath('data.0.key', self::PRESET_TORTA);
    }

    public function test_direct_upload_of_a_valid_photo_is_stored_and_normalized(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $product = $this->product($restaurant);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.products.photo', $product), [
                'image' => $this->validUpload(self::PRESET_ARROZ),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertUniformStoredImage($restaurant, $product);
    }

    public function test_invalid_uploaded_file_is_rejected_and_does_not_change_the_photo(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $product = $this->product($restaurant);

        $this->actingAsUser($owner)
            ->patch(route('restaurant.products.photo', $product), [
                'image' => UploadedFile::fake()->create('nota.txt', 4, 'text/plain'),
            ])
            ->assertSessionHasErrors('image');

        $this->assertNull($product->fresh()->image_path);
        $this->assertSame([], Storage::disk('public')->allFiles('products/'.$restaurant->id));
    }

    public function test_employees_cannot_use_quick_photo_and_foreign_owners_get_forbidden(): void
    {
        $restaurant = $this->restaurant();
        $product = $this->product($restaurant);

        foreach ([User::ROLE_CASHIER, User::ROLE_WAITER, User::ROLE_KITCHEN, User::ROLE_DELIVERY] as $role) {
            $employee = $this->user($restaurant, $role);

            $this->actingAsUser($employee)
                ->getJson(route('restaurant.products.photos', ['category' => 'Bebidas']))
                ->assertForbidden();

            $this->actingAsUser($employee)
                ->patch(route('restaurant.products.photo', $product), ['image_preset' => self::PRESET_LIMONADA])
                ->assertForbidden();
        }

        $otherRestaurant = $this->restaurant('Otro Restaurante');
        $foreignOwner = $this->user($otherRestaurant, User::ROLE_OWNER);

        $this->actingAsUser($foreignOwner)
            ->patch(route('restaurant.products.photo', $product), ['image_preset' => self::PRESET_LIMONADA])
            ->assertForbidden();

        $this->assertNull($product->fresh()->image_path);
    }

    public function test_owner_sees_quick_photo_controls_on_menu_and_import_pages(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);
        $category = $this->category($restaurant, 'Bebidas');
        $product = $this->product($restaurant, 'Limonada');
        $product->update(['category_id' => $category->id]);

        $this->actingAsUser($owner)
            ->get(route('restaurant.products'))
            ->assertOk()
            ->assertSee('Foto rápida')
            ->assertSee('Elegir foto')
            ->assertSee('data-photo-open="photo-'.$product->id.'"', false);

        $this->actingAsUser($owner)
            ->withSession([
                'menu_import_rows' => [[
                    'selected' => true,
                    'category' => 'Bebidas',
                    'name' => 'Limonada natural',
                    'description' => '',
                    'price' => '6000',
                    'prep_minutes' => 15,
                ]],
                'menu_import_text' => 'Bebidas'."\n".'Limonada natural: 6.000',
            ])
            ->get(route('restaurant.products.import'))
            ->assertOk()
            ->assertSee('Elegir foto')
            ->assertSee('import-photo-0', false)
            ->assertSee('items[0][image]', false)
            ->assertSee('items[0][image_preset]', false);
    }

    public function test_import_assigns_preset_and_uploaded_photos_with_uniform_dimensions(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);

        $this->actingAsUser($owner)
            ->post(route('restaurant.products.import.store'), [
                'items' => [
                    0 => [
                        'selected' => '1',
                        'category' => 'Bebidas',
                        'name' => 'Limonada natural',
                        'price' => '6000',
                        'image_preset' => self::PRESET_LIMONADA,
                    ],
                    1 => [
                        'selected' => '1',
                        'category' => 'Postres',
                        'name' => 'Torta de chocolate',
                        'price' => '9000',
                        'image' => $this->validUpload(self::PRESET_TORTA, 'torta.jpg'),
                    ],
                    2 => [
                        // Fila sin seleccionar: su preset no debe copiarse.
                        'category' => 'Entradas',
                        'name' => 'Ceviche',
                        'price' => '18000',
                        'image_preset' => 'entradas/ceviche-clasico.jpg',
                    ],
                ],
            ])
            ->assertRedirect(route('restaurant.products'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('products', 2);

        $limonada = Product::query()->where('name', 'Limonada natural')->firstOrFail();
        $torta = Product::query()->where('name', 'Torta de chocolate')->firstOrFail();

        $this->assertUniformStoredImage($restaurant, $limonada);
        $this->assertUniformStoredImage($restaurant, $torta);
        $this->assertNotSame($limonada->image_path, $torta->image_path, 'Cada plato debe tener su propia copia.');

        // Solo hay dos archivos de imagen, todos dentro de la carpeta del restaurante.
        $files = Storage::disk('public')->allFiles('products/'.$restaurant->id);
        $this->assertCount(2, $files);
    }

    public function test_import_rejects_an_invalid_uploaded_photo(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->user($restaurant, User::ROLE_OWNER);

        $this->actingAsUser($owner)
            ->post(route('restaurant.products.import.store'), [
                'items' => [
                    0 => [
                        'selected' => '1',
                        'category' => 'Bebidas',
                        'name' => 'Limonada natural',
                        'price' => '6000',
                        'image' => UploadedFile::fake()->create('foto.pdf', 4, 'application/pdf'),
                    ],
                ],
            ])
            ->assertSessionHasErrors('items.0.image');

        $this->assertDatabaseCount('products', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
