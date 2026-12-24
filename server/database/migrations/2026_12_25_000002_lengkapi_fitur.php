<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lapisan HPP, tarif gaji, PPOB, kiriman, pesan promosi, dan percakapan. */
return new class extends Migration
{
    private function make(string $table, callable $cols): void
    {
        Schema::create($table, function (Blueprint $t) use ($cols) {
            $t->uuid('id')->primary();
            $t->uuid('business_id')->index();
            $cols($t);
            $t->timestamps();
            $t->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
        });
    }

    public function up(): void
    {
        Schema::table('businesses', fn (Blueprint $t) => $t->unsignedInteger('epoch')->default(0)); // naik setiap kali cadangan dipulihkan
        Schema::table('products', function (Blueprint $t) {
            $t->unsignedInteger('weight_g')->default(0);
            $t->string('ppob_sku', 60)->nullable();
            $t->string('ppob_kind', 12)->nullable(); // prabayar, pascabayar
        });
        Schema::table('customers', function (Blueprint $t) {
            $t->timestamp('consent_at')->nullable();
            $t->string('consent_from', 60)->nullable();
        });
        Schema::table('devices', function (Blueprint $t) {
            $t->string('edc_terminal', 60)->nullable();
            $t->string('lan_addr', 60)->nullable();
        });
        Schema::table('payment_intents', fn (Blueprint $t) => $t->boolean('sandbox')->default(false));
        // Lapisan harga beli untuk HPP masuk pertama keluar pertama.
        $this->make('stock_layers', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->uuid('product_id');
            $t->bigInteger('qty_m');
            $t->bigInteger('unit_cost');
            $t->timestamp('received_at');
            $t->index(['outlet_id', 'product_id', 'received_at']);
        });
        $this->make('pay_profiles', function (Blueprint $t) {
            $t->uuid('user_id')->unique();
            $t->string('ptkp', 5)->default('TK/0');
            $t->string('worker', 12)->default('tetap'); // tetap, tidak_tetap
            $t->boolean('nik_valid')->default(true);
            $t->boolean('dtp')->default(false);
            $t->boolean('bpjs_kes')->default(false);
            $t->boolean('bpjs_tk')->default(false);
            $t->boolean('bpjs_jp')->default(false);
            $t->unsignedTinyInteger('extra_family')->default(0);
            $t->date('start_on')->nullable();
            $t->date('end_on')->nullable();
            $t->bigInteger('prev_net')->default(0);
            $t->bigInteger('prev_tax')->default(0);
        });
        $this->make('rate_tables', function (Blueprint $t) {
            $t->string('kind', 20);
            $t->date('effective_on');
            $t->json('data');
            $t->string('source', 400);
            $t->unique(['business_id', 'kind', 'effective_on']);
        });
        $this->make('ppob_tx', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->uuid('order_id')->index();
            $t->uuid('order_item_id')->unique();
            $t->string('provider', 20);
            $t->string('kind', 12);
            $t->string('sku', 60);
            $t->string('customer_no', 60);
            $t->string('ref_id', 40)->unique();
            $t->string('status', 12)->default('antre'); // antre, menunggu, sukses, gagal
            $t->bigInteger('price')->default(0);
            $t->bigInteger('cost')->default(0);
            $t->string('sn', 300)->nullable();
            $t->string('message', 300)->nullable();
            $t->json('data')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamp('next_at')->nullable();
            $t->index(['status', 'next_at']);
        });
        $this->make('shipments', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->uuid('order_id')->index();
            $t->string('provider', 20);
            $t->string('external_id', 100)->nullable()->index();
            $t->string('reference', 60)->unique();
            $t->string('courier', 40);
            $t->string('service', 60);
            $t->string('status', 30)->default('dibuat');
            $t->string('waybill', 80)->nullable();
            $t->string('link', 400)->nullable();
            $t->bigInteger('price')->default(0);
            $t->json('data')->nullable();
        });
        $this->make('broadcasts', function (Blueprint $t) {
            $t->string('name', 100);
            $t->string('template', 200);
            $t->string('language', 10)->default('id');
            $t->text('body');
            $t->json('params')->nullable();
            $t->json('audience')->nullable();
            $t->string('status', 10)->default('jalan'); // jalan, jeda, selesai, batal
            $t->string('note', 300)->nullable();
            $t->uuid('user_id')->nullable();
            $t->timestamp('start_at')->nullable();
        });
        $this->make('broadcast_items', function (Blueprint $t) {
            $t->uuid('broadcast_id')->index();
            $t->uuid('customer_id');
            $t->string('phone', 30);
            $t->string('status', 10)->default('antre'); // antre, kirim, terkirim, sampai, dibaca, gagal, lewati
            $t->string('message_id', 200)->nullable()->unique();
            $t->string('error', 300)->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('next_at')->nullable();
            $t->unique(['broadcast_id', 'customer_id']);
            $t->index(['status', 'next_at']);
        });
        $this->make('chats', function (Blueprint $t) {
            $t->string('channel', 5); // wa, ig, fb, uji
            $t->string('external_id', 120);
            $t->string('phone', 30)->nullable();
            $t->string('name', 120)->nullable();
            $t->uuid('customer_id')->nullable();
            $t->boolean('bot')->default(true);
            $t->unsignedInteger('unread')->default(0);
            $t->timestamp('last_at')->nullable();
            $t->timestamp('window_until')->nullable();
            $t->unique(['business_id', 'channel', 'external_id']);
        });
        $this->make('chat_messages', function (Blueprint $t) {
            $t->uuid('chat_id');
            $t->string('by', 10); // pelanggan, bot, ai, orang
            $t->uuid('user_id')->nullable();
            $t->text('text');
            $t->string('external_id', 200)->nullable();
            $t->string('status', 10)->default('terkirim');
            $t->string('error', 300)->nullable();
            $t->unique(['business_id', 'external_id']);
            $t->index(['chat_id', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['chat_messages', 'chats', 'broadcast_items', 'broadcasts', 'shipments', 'ppob_tx', 'rate_tables', 'pay_profiles', 'stock_layers'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('payment_intents', fn (Blueprint $t) => $t->dropColumn('sandbox'));
        Schema::table('devices', fn (Blueprint $t) => $t->dropColumn(['edc_terminal', 'lan_addr']));
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(['consent_at', 'consent_from']));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['weight_g', 'ppob_sku', 'ppob_kind']));
        Schema::table('businesses', fn (Blueprint $t) => $t->dropColumn('epoch'));
    }
};
