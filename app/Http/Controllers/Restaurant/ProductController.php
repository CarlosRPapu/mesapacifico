<?php
namespace App\Http\Controllers\Restaurant;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Services\ImageService;
use App\Services\ProductPhotoService;
use App\Services\PublicMenuCache;
use Illuminate\Http\Request;
class ProductController extends Controller
{
    public function index(Request $request){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);

        $categories=$r->categories()->with('products')->get();
        $selectedCategoryId=filter_var($request->query('categoria'),FILTER_VALIDATE_INT);
        $selectedCategory=$selectedCategoryId ? $categories->firstWhere('id',$selectedCategoryId) : null;
        $selectedCategoryId=$selectedCategory?->id;
        $search=trim((string) $request->query('q',''));
        $search=mb_substr($search,0,100);
        $needle=mb_strtolower($search);

        $visibleCategories=$categories
            ->map(function(Category $category) use ($selectedCategoryId,$needle){
                if($selectedCategoryId !== null && (int) $category->id !== (int) $selectedCategoryId){
                    return null;
                }

                $products=$category->products
                    ->sortBy(fn(Product $product)=>sprintf('%010d|%s',(int) ($product->sort_order ?? 0),mb_strtolower($product->name)))
                    ->when($needle !== '', fn($items)=>$items->filter(function(Product $product) use ($needle){
                        $haystack=mb_strtolower($product->name.' '.$product->description);

                        return mb_strpos($haystack,$needle) !== false;
                    }))
                    ->values();

                if($needle !== '' && $products->isEmpty()){
                    return null;
                }

                return ['category'=>$category,'products'=>$products];
            })
            ->filter()
            ->values();

        $visibleProductCount=$visibleCategories->sum(fn(array $group)=>$group['products']->count());
        $tables=$r->tables()->where('active',true)->orderBy('name')->get();
        $canCreateComanda=$request->user()->canOperateOrderType('dine_in') && $tables->isNotEmpty();

        return view('restaurant.products.index',compact(
            'r',
            'categories',
            'visibleCategories',
            'visibleProductCount',
            'selectedCategory',
            'selectedCategoryId',
            'search',
            'tables',
            'canCreateComanda',
        ));
    }
    public function store(Request $request, ProductPhotoService $photos){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);
        $data=$this->prepareProductData($request->validate(...array_values($this->productValidation())));
        if(!empty($data['category_id'])) abort_unless($r->categories()->whereKey($data['category_id'])->exists(),422);
        $imagePath=$photos->store($request->file('image'), $data['image_preset'] ?? null, (int) $r->id);
        if($imagePath) $data['image_path']=$imagePath;
        unset($data['image'],$data['image_preset']); $r->products()->create($data);
        return back()->with('ok','Producto creado.');
    }
    public function update(Request $request, Product $product, ProductPhotoService $photos){
        $r=$request->user()->business?->restaurant; abort_unless($r && (int) $product->restaurant_id===(int) $r->id,403);
        $data=$this->prepareProductData($request->validate(...array_values($this->productValidation())));
        if(!empty($data['category_id'])) abort_unless($r->categories()->whereKey($data['category_id'])->exists(),422);
        $imagePath=$photos->store($request->file('image'), $data['image_preset'] ?? null, (int) $r->id);
        $previous=$product->image_path;
        if($imagePath) $data['image_path']=$imagePath;
        unset($data['image'],$data['image_preset']); $product->update($data);
        if($imagePath && $previous!==$imagePath) $photos->delete($previous);
        return back()->with('ok','Producto actualizado.');
    }
    public function availability(Request $request, Product $product){
        $r=$request->user()->business?->restaurant; abort_unless($r && (int) $product->restaurant_id===(int) $r->id,403);
        if ($product->is_available) {
            $product->update(['is_available'=>false]);
        } else {
            $canRestock=$product->stock === null || (int)$product->stock > 0;
            $product->update([
                'is_available'=>$canRestock,
                'available'=>$canRestock,
                'is_sold_out'=>! $canRestock,
            ]);
        }
        return back();
    }
    public function stock(Request $request, Product $product){
        $r=$request->user()->business?->restaurant; abort_unless($r && (int) $product->restaurant_id===(int) $r->id,403);
        $data=$request->validate([
            'stock'=>['nullable','integer','min:0','max:99999'],
        ], [
            'stock.integer' => 'La cantidad disponible debe ser un número entero. Escribe solo cifras.',
            'stock.min' => 'La cantidad disponible no puede ser negativa. Escribe 0 o más.',
            'stock.max' => 'La cantidad disponible es demasiado alta. Reduce el valor.',
        ], [
            'stock' => 'cantidad disponible',
        ]);
        $stock=$data['stock'] ?? null;
        $product->update([
            'stock'=>$stock,
            'is_sold_out'=>$stock !== null && (int)$stock <= 0,
            'is_available'=>$stock === null || (int)$stock > 0,
        ]);
        return back()->with('ok','Stock actualizado.');
    }
    public function restoreAvailability(Request $request){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);
        $r->products()->get()->each(function(Product $product){
            $restockable=$product->stock === null || (int)$product->stock > 0;
            $product->update([
                'available'=>true,
                'is_available'=>$restockable,
                'is_sold_out'=>! $restockable,
            ]);
        });
        return back()->with('ok','Disponibilidad restaurada.');
    }

    /**
     * Reactiva en un solo clic todos los platos agotados/no disponibles y
     * reinicia el stock del día (stock = null). Se limita a los platos que
     * realmente están agotados, así no altera los que siguen con cantidades.
     */
    public function reactivateSoldOut(Request $request){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);

        $affected=$r->products()
            ->where(function($query){
                $query->where('is_sold_out', true)
                    ->orWhere('is_available', false)
                    ->orWhere('available', false);
            })
            ->update([
                'stock'=>null,
                'is_sold_out'=>false,
                'is_available'=>true,
                'available'=>true,
            ]);

        PublicMenuCache::forget((int) $r->id);

        $message = $affected > 0
            ? 'Se reactivaron '.$affected.' '.($affected === 1 ? 'plato' : 'platos').' y se reinició su stock del día.'
            : 'No había platos agotados para reactivar.';

        return back()->with('ok', $message);
    }
    private function prepareProductData(array $data): array
    {
        if (! array_key_exists('stock', $data)) {
            return $data;
        }

        $available = array_key_exists('available', $data) ? (bool) $data['available'] : true;

        if ($data['stock'] === null || $data['stock'] === '') {
            $data['stock'] = null;
            $data['is_sold_out'] = false;
            $data['is_available'] = $available;
            $data['available'] = $available;

            return $data;
        }

        $stock = max(0, (int) $data['stock']);
        $data['stock'] = $stock;
        $data['is_sold_out'] = $stock <= 0;
        $data['is_available'] = $available && $stock > 0;
        $data['available'] = $data['is_available'];

        return $data;
    }
    private function productValidation(): array
    {
        return [
            'rules' => [
                'name'=>['required','string','max:150'],
                'description'=>['nullable','string','max:1000'],
                'price'=>['required','numeric','min:0'],
                'category_id'=>['nullable','integer'],
                'prep_minutes'=>['required','integer','min:1','max:240'],
                'stock'=>['nullable','integer','min:0','max:99999'],
                'available'=>['nullable','boolean'],
                'image'=>['nullable','file','max:15360','mimetypes:'.ImageService::ACCEPTED_MIMES],
                'image_preset'=>['nullable','string','max:200'],
            ],
            'messages' => [
                'name.required' => 'El nombre del producto es obligatorio. Escríbelo para continuar.',
                'name.max' => 'El nombre del producto es demasiado largo. Máximo 150 caracteres; acórtalo.',
                'description.max' => 'La descripción es demasiado larga. Máximo 1000 caracteres; acórtala.',
                'price.required' => 'El precio es obligatorio. Escríbelo para continuar.',
                'price.numeric' => 'El precio debe ser un número. Escribe solo cifras, sin símbolos (ej. 12000).',
                'price.min' => 'El precio no puede ser negativo. Escribe un valor de 0 en adelante.',
                'category_id.integer' => 'La categoría seleccionada no es válida. Elige una de la lista.',
                'prep_minutes.required' => 'El tiempo de preparación es obligatorio. Escríbelo en minutos.',
                'prep_minutes.integer' => 'El tiempo de preparación debe ser un número entero de minutos. Escribe solo cifras.',
                'prep_minutes.min' => 'El tiempo de preparación debe ser al menos 1 minuto. Aumenta el valor.',
                'prep_minutes.max' => 'El tiempo de preparación es demasiado alto. Máximo 240 minutos; redúcelo.',
                'stock.integer' => 'La cantidad disponible debe ser un número entero. Escribe solo cifras.',
                'stock.min' => 'La cantidad disponible no puede ser negativa. Escribe 0 o más.',
                'stock.max' => 'La cantidad disponible es demasiado alta. Reduce el valor.',
                'available.boolean' => 'El estado del plato no es válido. Elige Disponible o Agotado.',
                'image.file' => 'La imagen debe ser un archivo válido. Selecciona un archivo de imagen.',
                'image.max' => 'La imagen es demasiado grande. Usa una de máximo 15 MB.',
                'image.mimetypes' => 'El formato de imagen no es compatible. Usa JPG, PNG, WEBP, GIF, AVIF, HEIC/HEIF, BMP o TIFF.',
            ],
            'attributes' => [
                'name' => 'nombre',
                'description' => 'descripción',
                'price' => 'precio',
                'category_id' => 'categoría',
                'prep_minutes' => 'tiempo de preparación',
                'stock' => 'cantidad disponible',
                'available' => 'estado',
                'image' => 'imagen',
                'image_preset' => 'foto elegida',
            ],
        ];
    }
}
