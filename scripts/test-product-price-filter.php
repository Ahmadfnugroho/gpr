<?php

// Run: php scripts/test-product-price-filter.php. No application bootstrap or .env.
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Http\Controllers\Api\ProductController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$app = new Illuminate\Foundation\Application(dirname(__DIR__));
$app->instance('env', 'testing');
$app->instance('config', new Illuminate\Config\Repository([
    'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]],
    'activitylog' => ['enabled' => false],
]));
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
foreach ([Illuminate\Events\EventServiceProvider::class, Illuminate\Database\DatabaseServiceProvider::class, Illuminate\Translation\TranslationServiceProvider::class, Illuminate\Validation\ValidationServiceProvider::class] as $provider) {
    $app->register($provider);
}
$app->register(Illuminate\Filesystem\FilesystemServiceProvider::class);
Request::macro('validate', function (array $rules) {
    return app('validator')->make($this->all(), $rules)->validate();
});
Illuminate\Support\Facades\Http::preventStrayRequests();
$app->boot();

Schema::create('products', function (Blueprint $table) {
    $table->id();
    $table->string('name');
    $table->unsignedInteger('price');
    $table->integer('category_id');
    $table->integer('brand_id');
    $table->integer('sub_category_id')->nullable();
    $table->string('status')->default('available');
    $table->boolean('premiere')->default(false);
    $table->boolean('is_rental_include')->default(false);
});
foreach (['categories', 'brands', 'sub_categories'] as $name) {
    Schema::create($name, function (Blueprint $table) {
        $table->id();
        foreach (['name', 'slug', 'logo', 'photo'] as $column) {
            $table->string($column)->nullable();
        }
        $table->boolean('premiere')->default(false);
        $table->integer('category_id')->nullable();
        $table->softDeletes();
    });
}
foreach (['product_items', 'product_photos', 'product_specifications', 'rental_includes'] as $name) {
    Schema::create($name, function (Blueprint $table) {
        $table->id();
        $table->integer('product_id');
        foreach (['serial_number', 'photo', 'name'] as $column) {
            $table->string($column)->nullable();
        }
        $table->boolean('is_available')->default(true);
        $table->softDeletes();
    });
}
foreach (['categories', 'brands'] as $table) {
    DB::table($table)->insert([
        ['id' => 1, 'slug' => 'a'], ['id' => 2, 'slug' => 'b'], ['id' => 3, 'slug' => 'c'],
    ]);
}
$fixtures = [];
foreach ([0, 30000, 50000, 99999, 100000, 200000, 300000, 300001] as $price) {
    foreach ([1, 2, 3] as $category) {
        foreach ([1, 2, 3] as $brand) {
            $fixtures[] = ['id' => count($fixtures) + 1, 'name' => 'Fixture', 'price' => $price, 'category_id' => $category, 'brand_id' => $brand];
        }
    }
}
DB::table('products')->insert(array_map(function ($row) {
    $product = new App\Models\Product(['price' => $row['price']]);
    return array_replace($row, ['price' => $product->getAttributes()['price']]);
}, $fixtures));
$representative = App\Models\Product::where('price', 20000000)->firstOrFail();
if ($representative->price !== 200000.0) {
    throw new RuntimeException('Storage 20000000 must expose price 200000');
}
$passed = 1;
$cases = [
    'unfiltered' => [],
    'lower inclusive' => ['price_min' => '100000'],
    'upper inclusive' => ['price_max' => '300000'],
    'both inclusive' => ['price_min' => '100000', 'price_max' => '300000'],
    'equal bounds' => ['price_min' => '100000', 'price_max' => '100000'],
    'zero upper bound' => ['price_max' => '0'],
    'empty bounds' => ['price_min' => '', 'price_max' => ''],
    'reversed bounds' => ['price_min' => '300000', 'price_max' => '100000'],
];
foreach ($cases as $name => $bounds) {
    foreach ([[], ['category' => 'a'], ['brand' => 'b'], ['category' => 'a', 'brand' => 'b'], ['category' => ['a', 'b'], 'brand' => ['a', 'b']]] as $filters) {
        $request = Request::create('/api/products', 'GET', $bounds + $filters + ['limit' => 1000]);
        $app->instance('request', $request);
        $result = (new ProductController())->index($request)->resource;
        $actual = $result->getCollection()->pluck('id')->all();
        if ($name === 'both inclusive' && $filters === []) {
            if ($result->total() !== 27 || !in_array($representative->id, $actual, true)) {
                throw new RuntimeException('100000-300000 must include the product priced 200000 and both boundaries');
            }
            foreach ($result->getCollection() as $product) {
                $resource = new App\Http\Resources\Api\ProductResource($product);
                if ($resource->price < 100000 || $resource->price > 300000) {
                    throw new RuntimeException('Resource price outside requested bounds');
                }
            }
        }
        $expected = array_column(array_filter($fixtures, function ($row) use ($bounds, $filters) {
            if (isset($bounds['price_min']) && $bounds['price_min'] !== '' && $row['price'] < $bounds['price_min']) return false;
            if (isset($bounds['price_max']) && $bounds['price_max'] !== '' && $row['price'] > $bounds['price_max']) return false;
            foreach (['category', 'brand'] as $field) {
                if (isset($filters[$field]) && !in_array(['a', 'b', 'c'][$row[$field . '_id'] - 1], (array) $filters[$field], true)) return false;
            }
            return true;
        }), 'id');
        sort($actual);
        sort($expected);
        if ($actual !== $expected || $result->total() !== count($expected)) {
            throw new RuntimeException($name . ' ' . json_encode($filters) . ': unexpected products or pagination total');
        }
        ++$passed;
    }
}
foreach (['price_min', 'price_max'] as $field) {
    foreach (['invalid', '-1', ['100000']] as $value) {
        try {
            (new ProductController())->index(Request::create('/api/products', 'GET', [$field => $value]));
            throw new RuntimeException('Invalid price accepted: ' . $field);
        } catch (Illuminate\Validation\ValidationException $e) {
            if (!isset($e->errors()[$field])) throw $e;
            ++$passed;
        }
    }
}
echo "PASS: {$passed} isolated SQLite product price checks (inclusive bounds, category/brand AND, multi-value OR, validation).\n";
