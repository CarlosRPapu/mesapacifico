<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            if (! Schema::hasColumn('restaurants', 'order_flow_mode')) {
                $table->string('order_flow_mode', 30)->default('direct_to_kitchen')->after('status');
            }
            if (! Schema::hasColumn('restaurants', 'command_output_mode')) {
                $table->string('command_output_mode', 30)->default('kds_only')->after('order_flow_mode');
            }
            if (! Schema::hasColumn('restaurants', 'ticket_paper_width')) {
                $table->string('ticket_paper_width', 10)->default('80mm')->after('command_output_mode');
            }
            if (! Schema::hasColumn('restaurants', 'show_prices_on_ticket')) {
                $table->boolean('show_prices_on_ticket')->default(false)->after('ticket_paper_width');
            }
        });

        if (! Schema::hasTable('table_sessions')) {
            Schema::create('table_sessions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('restaurant_table_id')->constrained('restaurant_tables')->cascadeOnDelete();
                $table->uuid('token')->unique();
                $table->string('status', 20)->default('open');
                $table->string('origin', 10)->default('direct');
                $table->timestamp('opened_at')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamp('last_activity_at')->nullable();
                $table->timestamps();

                $table->index(['restaurant_id', 'status']);
                $table->index(['restaurant_table_id', 'status']);
            });
        }

        if (! Schema::hasTable('order_rounds')) {
            Schema::create('order_rounds', function (Blueprint $table) {
                $table->id();
                $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('restaurant_table_id')->constrained('restaurant_tables')->cascadeOnDelete();
                $table->foreignId('table_session_id')->constrained('table_sessions')->cascadeOnDelete();
                $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
                $table->unsignedInteger('round_number');
                $table->string('status', 20)->default('pending');
                $table->string('origin', 10)->default('direct');
                $table->string('diner_alias', 80)->nullable();
                $table->string('guest_token', 64)->nullable();
                $table->string('idempotency_key', 128)->unique();
                $table->text('notes')->nullable();
                $table->decimal('subtotal', 12, 2)->default(0);
                $table->decimal('discount_total', 12, 2)->default(0);
                $table->decimal('total', 12, 2)->default(0);
                $table->boolean('requires_confirmation')->default(false);
                $table->timestamp('confirmed_at')->nullable();
                $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('printed_at')->nullable();
                $table->timestamp('ready_at')->nullable();
                $table->timestamp('served_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->unsignedInteger('print_count')->default(0);
                $table->timestamps();

                $table->unique(['table_session_id', 'round_number']);
                $table->index(['restaurant_id', 'status', 'created_at']);
                $table->index(['restaurant_table_id', 'status']);
            });
        }

        if (! Schema::hasTable('order_round_items')) {
            Schema::create('order_round_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('order_round_id')->constrained('order_rounds')->cascadeOnDelete();
                $table->foreignId('order_item_id')->nullable()->constrained('order_items')->nullOnDelete();
                $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
                $table->foreignId('combo_id')->nullable()->constrained('combos')->nullOnDelete();
                $table->string('item_type', 20)->default('product');
                $table->string('product_name');
                $table->unsignedInteger('quantity');
                $table->decimal('unit_price', 12, 2)->default(0);
                $table->decimal('subtotal', 12, 2)->default(0);
                $table->decimal('discount_total', 12, 2)->default(0);
                $table->text('notes')->nullable();
                $table->json('modifiers')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_round_items');
        Schema::dropIfExists('order_rounds');
        Schema::dropIfExists('table_sessions');

        Schema::table('restaurants', function (Blueprint $table) {
            foreach (['order_flow_mode', 'command_output_mode', 'ticket_paper_width', 'show_prices_on_ticket'] as $column) {
                if (Schema::hasColumn('restaurants', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
