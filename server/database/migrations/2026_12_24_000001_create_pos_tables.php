<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Uang: bilangan bulat rupiah. Jumlah barang: per-seribu (kolom *_m). Persen: basis poin (kolom *_bp).
 * Kolom rev: nomor revisi per usaha, dipakai perangkat untuk menarik perubahan.
 */
return new class extends Migration
{
    private function make(string $table, callable $cols, bool $sync = true): void
    {
        Schema::create($table, function (Blueprint $t) use ($cols, $sync) {
            $t->uuid('id')->primary();
            $t->uuid('business_id');
            $cols($t);
            if ($sync) {
                $t->unsignedBigInteger('rev')->default(0);
                $t->index(['business_id', 'rev']);
                $t->softDeletes();
            } else {
                $t->index('business_id');
            }
            $t->timestamps();
            $t->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
        });
    }

    public function up(): void
    {
        Schema::create('businesses', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->unique();
            $t->string('type', 30)->default('toko');
            $t->boolean('is_demo')->default(false);
            $t->json('settings')->nullable();
            $t->text('secrets')->nullable();
            $t->unsignedBigInteger('rev')->default(0);
            $t->timestamps();
        });

        $this->make('outlets', function (Blueprint $t) {
            $t->string('name');
            $t->string('code', 10);
            $t->string('type', 20)->default('toko'); // toko, gudang, dapur
            $t->string('address')->nullable();
            $t->string('phone', 30)->nullable();
            $t->double('lat')->nullable();
            $t->double('lng')->nullable();
            $t->boolean('is_franchise')->default(false);
            $t->unsignedInteger('royalty_bp')->default(0);
            $t->json('settings')->nullable();
            $t->boolean('active')->default(true);
            $t->unique(['business_id', 'code']);
        });

        $this->make('roles', function (Blueprint $t) {
            $t->string('name');
            $t->json('permissions');
            $t->boolean('locked')->default(false);
        });

        $this->make('users', function (Blueprint $t) {
            $t->uuid('role_id');
            $t->string('name');
            $t->string('email')->nullable()->unique();
            $t->string('phone', 30)->nullable();
            $t->string('password')->nullable();
            $t->string('pin_salt', 64)->nullable();
            $t->text('pin_key')->nullable();
            $t->string('pin_check', 64)->nullable();
            $t->json('outlet_ids')->nullable();
            $t->unsignedInteger('commission_bp')->default(0);
            $t->string('pay_type', 20)->default('bulanan'); // bulanan, harian, jam
            $t->bigInteger('base_pay')->default(0);
            $t->bigInteger('allowance')->default(0);
            $t->boolean('active')->default(true);
        });

        $this->make('devices', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->string('name');
            $t->string('code', 6);
            $t->string('mode', 20)->default('kasir');
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->unique(['business_id', 'code']);
        });

        Schema::create('tokens', function (Blueprint $t) {
            $t->id();
            $t->uuid('business_id');
            $t->string('kind', 10); // user, device, api
            $t->string('hash', 64)->unique();
            $t->uuid('user_id')->nullable()->index();
            $t->uuid('device_id')->nullable()->index();
            $t->string('name')->nullable();
            $t->json('scopes')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
            $t->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
        });

        // ---------- produk ----------
        $this->make('categories', function (Blueprint $t) {
            $t->string('name');
            $t->string('color', 9)->nullable();
            $t->integer('sort')->default(0);
            $t->uuid('station_id')->nullable();
        });
        $this->make('stations', function (Blueprint $t) {
            $t->string('name');
            $t->unsignedInteger('late_minutes')->default(15);
        });
        $this->make('price_levels', function (Blueprint $t) {
            $t->string('name');
            $t->string('channel', 20)->nullable();
            $t->unsignedInteger('channel_fee_bp')->default(0);
        });
        $this->make('modifier_groups', function (Blueprint $t) {
            $t->string('name');
            $t->unsignedInteger('min_select')->default(0);
            $t->unsignedInteger('max_select')->default(1);
            $t->json('options'); // [{id,name,price,product_id,qty_m}]
        });
        $this->make('products', function (Blueprint $t) {
            $t->uuid('parent_id')->nullable()->index();
            $t->uuid('category_id')->nullable()->index();
            $t->string('name');
            $t->string('variant_name')->nullable();
            $t->string('sku', 60)->nullable();
            $t->string('barcode', 60)->nullable()->index();
            $t->string('type', 20)->default('barang'); // barang, jasa, bahan, paket, sewa, ppob
            $t->bigInteger('price')->default(0);
            $t->bigInteger('cost')->default(0);
            $t->string('unit', 20)->default('pcs');
            $t->boolean('has_variants')->default(false);
            $t->boolean('track_stock')->default(true);
            $t->boolean('track_batch')->default(false);
            $t->boolean('track_serial')->default(false);
            $t->boolean('by_weight')->default(false);
            $t->boolean('open_price')->default(false);
            $t->boolean('tax_exempt')->default(false);
            $t->boolean('favorite')->default(false);
            $t->boolean('online')->default(true);
            $t->boolean('active')->default(true);
            $t->bigInteger('min_stock_m')->default(0);
            $t->json('prices')->nullable();          // [{outlet_id,level_id,min_qty_m,price}]
            $t->json('units')->nullable();           // [{name,barcode,factor_m,price}]
            $t->json('components')->nullable();      // [{product_id,qty_m}]
            $t->json('modifier_group_ids')->nullable();
            $t->json('schedule')->nullable();        // {days:[0..6],from,to}
            $t->json('off_outlets')->nullable();     // outlet yang menandai "habis"
            $t->uuid('station_id')->nullable();
            $t->unsignedInteger('course')->default(0);
            $t->unsignedInteger('duration_min')->default(0);
            $t->unsignedInteger('warranty_days')->default(0);
            $t->unsignedInteger('commission_bp')->default(0);
            $t->bigInteger('commission_amount')->default(0);
            $t->uuid('consignor_id')->nullable();
            $t->unsignedInteger('package_uses')->default(0);
            $t->string('allergens')->nullable();
            $t->string('image')->nullable();
            $t->string('description', 1000)->nullable();
            $t->unique(['business_id', 'sku']);
        });

        // ---------- stok ----------
        $this->make('stocks', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->uuid('product_id');
            $t->bigInteger('qty_m')->default(0);
            $t->bigInteger('avg_cost')->default(0);
            $t->unique(['outlet_id', 'product_id']);
        });
        $this->make('stock_movements', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->uuid('product_id');
            $t->string('type', 20);
            $t->bigInteger('qty_m');
            $t->bigInteger('unit_cost')->default(0);
            $t->bigInteger('value')->default(0);
            $t->bigInteger('balance_m')->default(0);
            $t->string('ref_type', 20)->nullable();
            $t->uuid('ref_id')->nullable()->index();
            $t->string('uniq', 190)->unique();
            $t->string('note')->nullable();
            $t->uuid('user_id')->nullable();
            $t->dateTime('moved_at');
            $t->index(['outlet_id', 'product_id', 'moved_at']);
        }, false);
        $this->make('stock_batches', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->uuid('product_id');
            $t->string('batch_no', 60);
            $t->date('expires_on')->nullable();
            $t->bigInteger('qty_m')->default(0);
            $t->unique(['outlet_id', 'product_id', 'batch_no']);
        }, false);
        $this->make('serials', function (Blueprint $t) {
            $t->uuid('product_id');
            $t->uuid('outlet_id');
            $t->string('serial', 100);
            $t->string('status', 20)->default('ada'); // ada, terjual, hilang
            $t->uuid('order_id')->nullable();
            $t->unique(['business_id', 'product_id', 'serial']);
        }, false);
        $this->make('suppliers', function (Blueprint $t) {
            $t->string('name');
            $t->string('phone', 30)->nullable();
            $t->string('email')->nullable();
            $t->string('address')->nullable();
            $t->unsignedInteger('term_days')->default(0);
            $t->boolean('is_consignor')->default(false);
            $t->string('note')->nullable();
        });
        $this->make('purchases', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->uuid('supplier_id')->nullable();
            $t->string('no', 40);
            $t->string('supplier_ref', 60)->nullable();
            $t->string('status', 20)->default('draf'); // draf, dipesan, sebagian, diterima, batal
            $t->date('date');
            $t->date('due_date')->nullable();
            $t->bigInteger('subtotal')->default(0);
            $t->bigInteger('discount')->default(0);
            $t->bigInteger('tax')->default(0);
            $t->bigInteger('shipping')->default(0);
            $t->bigInteger('total')->default(0);
            $t->bigInteger('received_value')->default(0);
            $t->bigInteger('paid')->default(0);
            $t->json('items'); // [{id,product_id,name,unit,factor_m,qty_m,received_m,cost,batch_no,expires_on,serials}]
            $t->string('note')->nullable();
            $t->uuid('user_id')->nullable();
            $t->unique(['business_id', 'no']);
        }, false);
        $this->make('stock_docs', function (Blueprint $t) {
            $t->string('type', 20); // opname, transfer, permintaan, rusak, produksi, bongkar, koreksi, retur_beli
            $t->string('no', 40);
            $t->uuid('outlet_id');
            $t->uuid('to_outlet_id')->nullable();
            $t->string('status', 20)->default('draf'); // draf, dikirim, selesai, batal
            $t->date('date');
            $t->json('items');
            $t->json('meta')->nullable();
            $t->string('note')->nullable();
            $t->uuid('user_id')->nullable();
            $t->unique(['business_id', 'no']);
        }, false);

        // ---------- pelanggan ----------
        $this->make('customer_tiers', function (Blueprint $t) {
            $t->string('name');
            $t->bigInteger('min_spend')->default(0);
            $t->unsignedInteger('point_multiplier_bp')->default(10000);
        });
        $this->make('customers', function (Blueprint $t) {
            $t->string('name');
            $t->string('phone', 30)->nullable()->index();
            $t->string('email')->nullable();
            $t->date('birthday')->nullable();
            $t->string('address')->nullable();
            $t->string('member_no', 40)->nullable();
            $t->uuid('tier_id')->nullable();
            $t->uuid('price_level_id')->nullable();
            $t->bigInteger('credit_limit')->default(0);
            $t->bigInteger('debt')->default(0);
            $t->bigInteger('points')->default(0);
            $t->bigInteger('store_credit')->default(0);
            $t->bigInteger('total_spend')->default(0);
            $t->unsignedInteger('visits')->default(0);
            $t->timestamp('last_visit_at')->nullable();
            $t->boolean('consent_marketing')->default(false);
            $t->json('tags')->nullable();
            $t->string('note')->nullable();
        });
        $this->make('customer_ledger', function (Blueprint $t) {
            $t->uuid('customer_id')->index();
            $t->string('kind', 10); // piutang, poin, saldo
            $t->bigInteger('amount');
            $t->bigInteger('balance')->default(0);
            $t->string('ref_type', 20)->nullable();
            $t->uuid('ref_id')->nullable()->index();
            $t->string('method', 20)->nullable();
            $t->string('note')->nullable();
            $t->string('uniq', 190)->unique();
            $t->date('due_date')->nullable();
            $t->uuid('user_id')->nullable();
        }, false);
        $this->make('customer_packages', function (Blueprint $t) {
            $t->uuid('customer_id')->index();
            $t->uuid('product_id');
            $t->uuid('order_id')->nullable();
            $t->string('name');
            $t->unsignedInteger('uses')->default(0);
            $t->unsignedInteger('used')->default(0);
            $t->date('expires_on')->nullable();
        });
        $this->make('promos', function (Blueprint $t) {
            $t->string('name');
            $t->string('type', 20); // persen, nominal, harga, beli_gratis, belanja_min
            $t->bigInteger('value')->default(0);
            $t->bigInteger('max_discount')->default(0);
            $t->bigInteger('min_total')->default(0);
            $t->bigInteger('min_qty_m')->default(0);
            $t->bigInteger('free_qty_m')->default(0);
            $t->json('product_ids')->nullable();
            $t->json('category_ids')->nullable();
            $t->json('outlet_ids')->nullable();
            $t->json('tier_ids')->nullable();
            $t->json('channels')->nullable();
            $t->boolean('members_only')->default(false);
            $t->boolean('birthday_only')->default(false);
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->json('days')->nullable();
            $t->string('time_from', 5)->nullable();
            $t->string('time_to', 5)->nullable();
            $t->boolean('active')->default(true);
        });
        $this->make('vouchers', function (Blueprint $t) {
            $t->string('code', 40);
            $t->string('name');
            $t->string('type', 10)->default('persen'); // persen, nominal
            $t->bigInteger('value')->default(0);
            $t->bigInteger('max_discount')->default(0);
            $t->bigInteger('min_total')->default(0);
            $t->unsignedInteger('quota')->default(0);
            $t->unsignedInteger('used')->default(0);
            $t->uuid('customer_id')->nullable();
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->boolean('active')->default(true);
            $t->unique(['business_id', 'code']);
        });
        $this->make('gift_cards', function (Blueprint $t) {
            $t->string('code', 40);
            $t->bigInteger('initial')->default(0);
            $t->bigInteger('balance')->default(0);
            $t->date('expires_on')->nullable();
            $t->boolean('active')->default(true);
            $t->unique(['business_id', 'code']);
        }, false);
        $this->make('feedbacks', function (Blueprint $t) {
            $t->uuid('order_id')->nullable()->unique();
            $t->uuid('outlet_id')->nullable();
            $t->unsignedTinyInteger('score');
            $t->string('comment', 1000)->nullable();
        }, false);

        // ---------- penjualan ----------
        $this->make('dining_tables', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->string('area', 60)->default('Utama');
            $t->string('name', 40);
            $t->unsignedInteger('seats')->default(4);
            $t->integer('x')->default(0);
            $t->integer('y')->default(0);
            $t->string('shape', 10)->default('kotak');
            $t->unsignedInteger('time_limit_min')->default(0);
            $t->string('qr_token', 40)->unique();
        });
        $this->make('bookings', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->string('kind', 12)->default('meja'); // meja, janji
            $t->uuid('customer_id')->nullable();
            $t->string('name');
            $t->string('phone', 30)->nullable();
            $t->uuid('table_id')->nullable();
            $t->uuid('product_id')->nullable();
            $t->uuid('staff_id')->nullable();
            $t->unsignedInteger('pax')->default(1);
            $t->dateTime('starts_at');
            $t->dateTime('ends_at')->nullable();
            $t->string('status', 20)->default('baru'); // baru, dikonfirmasi, datang, selesai, batal, tidak_datang
            $t->uuid('order_id')->nullable();
            $t->string('source', 20)->default('kasir');
            $t->string('note')->nullable();
            $t->string('token', 40)->unique();
        });
        $this->make('shifts', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->uuid('device_id')->nullable();
            $t->uuid('user_id');
            $t->dateTime('opened_at');
            $t->bigInteger('opening_cash')->default(0);
            $t->dateTime('closed_at')->nullable();
            $t->uuid('closed_by')->nullable();
            $t->bigInteger('expected_cash')->nullable();
            $t->bigInteger('counted_cash')->nullable();
            $t->bigInteger('difference')->nullable();
            $t->json('denominations')->nullable();
            $t->json('summary')->nullable();
            $t->string('note')->nullable();
        });
        $this->make('cash_moves', function (Blueprint $t) {
            $t->uuid('shift_id')->index();
            $t->string('type', 10); // masuk, keluar
            $t->bigInteger('amount');
            $t->string('reason');
            $t->uuid('expense_id')->nullable();
            $t->uuid('user_id');
        });
        $this->make('orders', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->string('no', 40);
            $t->string('token', 40)->unique();
            $t->string('kind', 12)->default('jual'); // jual, penawaran, preorder, servis, sewa
            $t->string('channel', 20)->default('toko');
            $t->string('status', 12)->default('buka'); // buka, selesai, void, batal
            $t->string('stage', 20)->nullable();       // tahap servis / pengiriman / pesanan online
            $t->unsignedInteger('queue_no')->nullable();
            $t->uuid('table_id')->nullable()->index();
            $t->uuid('customer_id')->nullable()->index();
            $t->string('guest_name')->nullable();
            $t->string('guest_phone', 30)->nullable();
            $t->unsignedInteger('pax')->default(1);
            $t->uuid('device_id')->nullable();
            $t->uuid('shift_id')->nullable()->index();
            $t->uuid('cashier_id')->nullable();
            $t->json('cfg')->nullable();
            $t->json('discount')->nullable();
            $t->string('voucher_code', 40)->nullable();
            $t->bigInteger('voucher_amount')->default(0);
            $t->bigInteger('points_used')->default(0);
            $t->bigInteger('points_amount')->default(0);
            $t->bigInteger('points_earned')->default(0);
            $t->bigInteger('gross')->default(0);
            $t->bigInteger('item_discount')->default(0);
            $t->bigInteger('order_discount')->default(0);
            $t->bigInteger('net')->default(0);
            $t->bigInteger('service')->default(0);
            $t->bigInteger('tax')->default(0);
            $t->bigInteger('delivery_fee')->default(0);
            $t->bigInteger('tip')->default(0);
            $t->bigInteger('rounding')->default(0);
            $t->bigInteger('total')->default(0);
            $t->bigInteger('paid')->default(0);
            $t->bigInteger('cogs')->default(0);
            $t->bigInteger('refunded')->default(0);
            $t->bigInteger('channel_fee')->default(0);
            $t->string('channel_ref', 60)->nullable();
            $t->json('meta')->nullable();   // alamat antar, kurir, unit servis, tanggal sewa, dst.
            $t->json('flags')->nullable();  // hal yang perlu dilihat pemilik
            $t->string('note', 500)->nullable();
            $t->date('due_date')->nullable();
            $t->dateTime('opened_at');
            $t->dateTime('sold_at')->nullable();
            $t->date('business_date')->nullable();
            $t->unsignedTinyInteger('sold_hour')->nullable();
            $t->uuid('voided_by')->nullable();
            $t->string('void_reason')->nullable();
            $t->unique(['business_id', 'no']);
            $t->index(['outlet_id', 'status', 'business_date']);
        });
        Schema::create('order_items', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id')->index();
            $t->uuid('order_id')->index();
            $t->uuid('product_id')->nullable()->index();
            $t->uuid('category_id')->nullable();
            $t->string('name');
            $t->string('unit', 20)->default('pcs');
            $t->bigInteger('factor_m')->default(1000);
            $t->bigInteger('qty_m');
            $t->bigInteger('price');
            $t->json('modifiers')->nullable();
            $t->json('discount')->nullable();
            $t->uuid('promo_id')->nullable();
            $t->bigInteger('promo_amount')->default(0);
            $t->bigInteger('gross')->default(0);
            $t->bigInteger('item_discount')->default(0);
            $t->bigInteger('order_discount')->default(0);
            $t->bigInteger('net')->default(0);
            $t->bigInteger('service')->default(0);
            $t->bigInteger('tax')->default(0);
            $t->bigInteger('total')->default(0);
            $t->bigInteger('cogs')->default(0);
            $t->boolean('tax_exempt')->default(false);
            $t->bigInteger('refunded_m')->default(0);
            $t->bigInteger('refunded_amount')->default(0);
            $t->string('note')->nullable();
            $t->uuid('staff_id')->nullable()->index();
            $t->uuid('station_id')->nullable();
            $t->unsignedInteger('course')->default(0);
            $t->string('kitchen', 12)->nullable(); // antre, masak, siap, saji
            $t->dateTime('sent_at')->nullable();
            $t->dateTime('ready_at')->nullable();
            $t->json('meta')->nullable();          // serial, batch, seat
            $t->boolean('voided')->default(false);
            $t->unsignedBigInteger('line_rev')->default(0);
            $t->integer('sort')->default(0);
            $t->timestamps();
            $t->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });
        Schema::create('payments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id')->index();
            $t->uuid('outlet_id')->index();
            $t->uuid('order_id')->index();
            $t->uuid('shift_id')->nullable()->index();
            $t->string('method', 20);
            $t->bigInteger('amount');
            $t->bigInteger('tendered')->default(0);
            $t->bigInteger('change')->default(0);
            $t->bigInteger('fee')->default(0);
            $t->string('ref', 100)->nullable();
            $t->uuid('intent_id')->nullable()->unique();
            $t->boolean('verified')->default(false);
            $t->boolean('is_deposit')->default(false);
            $t->string('currency', 3)->nullable();
            $t->bigInteger('fx_rate')->nullable();
            $t->bigInteger('fx_amount_c')->nullable();
            $t->dateTime('paid_at');
            $t->date('business_date');
            $t->uuid('user_id')->nullable();
            $t->boolean('reversed')->default(false);
            $t->uuid('bank_line_id')->nullable();
            $t->timestamps();
            $t->index(['outlet_id', 'business_date', 'method']);
        });
        $this->make('refunds', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->uuid('order_id')->index();
            $t->uuid('shift_id')->nullable()->index();
            $t->string('no', 40);
            $t->json('items'); // [{line_id,product_id,name,qty_m,amount,restock}]
            $t->json('payouts'); // [{method,amount}]
            $t->bigInteger('amount');
            $t->bigInteger('net')->default(0);
            $t->bigInteger('tax')->default(0);
            $t->bigInteger('service')->default(0);
            $t->bigInteger('cogs')->default(0);
            $t->bigInteger('exchange_used')->default(0);
            $t->string('reason');
            $t->uuid('user_id');
            $t->uuid('approved_by')->nullable();
            $t->dateTime('refunded_at');
            $t->date('business_date');
        });
        $this->make('payment_intents', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->uuid('order_id')->index();
            $t->string('provider', 20);
            $t->string('kind', 10)->default('qris'); // qris, link
            $t->bigInteger('amount');
            $t->string('status', 12)->default('menunggu'); // menunggu, lunas, gagal, kedaluwarsa
            $t->string('external_id', 100)->unique();
            $t->string('provider_ref', 190)->nullable()->index();
            $t->text('qr_string')->nullable();
            $t->string('url', 500)->nullable();
            $t->dateTime('expires_at')->nullable();
            $t->dateTime('paid_at')->nullable();
        }, false);

        // ---------- karyawan ----------
        $this->make('attendances', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->uuid('user_id')->index();
            $t->dateTime('in_at');
            $t->dateTime('out_at')->nullable();
            $t->json('in_meta')->nullable();
            $t->json('out_meta')->nullable();
            $t->integer('late_minutes')->default(0);
            $t->string('note')->nullable();
        }, false);
        $this->make('work_schedules', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->uuid('user_id')->index();
            $t->date('date');
            $t->string('start', 5);
            $t->string('end', 5);
            $t->string('note')->nullable();
        }, false);
        $this->make('payrolls', function (Blueprint $t) {
            $t->uuid('user_id')->index();
            $t->string('period', 7);
            $t->json('detail');
            $t->bigInteger('total');
            $t->string('status', 12)->default('draf'); // draf, dibayar
            $t->date('paid_on')->nullable();
            $t->unique(['user_id', 'period']);
        }, false);
        $this->make('sales_targets', function (Blueprint $t) {
            $t->uuid('outlet_id')->nullable();
            $t->uuid('user_id')->nullable();
            $t->string('period', 7);
            $t->bigInteger('amount');
        }, false);

        // ---------- keuangan ----------
        $this->make('accounts', function (Blueprint $t) {
            $t->string('code', 10);
            $t->string('name');
            $t->string('type', 12); // aset, utang, modal, pendapatan, beban
            $t->boolean('system')->default(false);
            $t->unique(['business_id', 'code']);
        }, false);
        $this->make('journals', function (Blueprint $t) {
            $t->uuid('outlet_id')->nullable();
            $t->date('date')->index();
            $t->string('ref_type', 20)->nullable();
            $t->uuid('ref_id')->nullable()->index();
            $t->string('uniq', 190)->unique();
            $t->string('memo')->nullable();
            $t->uuid('user_id')->nullable();
        }, false);
        Schema::create('journal_lines', function (Blueprint $t) {
            $t->id();
            $t->uuid('journal_id')->index();
            $t->uuid('account_id')->index();
            $t->bigInteger('debit')->default(0);
            $t->bigInteger('credit')->default(0);
            $t->foreign('journal_id')->references('id')->on('journals')->cascadeOnDelete();
        });
        $this->make('expenses', function (Blueprint $t) {
            $t->uuid('outlet_id');
            $t->uuid('account_id');
            $t->date('date');
            $t->bigInteger('amount');
            $t->string('method', 20)->default('tunai');
            $t->string('note')->nullable();
            $t->uuid('user_id')->nullable();
        }, false);
        $this->make('bank_lines', function (Blueprint $t) {
            $t->date('date');
            $t->bigInteger('amount');
            $t->string('description')->nullable();
            $t->string('status', 12)->default('belum'); // belum, cocok, abaikan
            $t->string('uniq', 190)->unique();
        }, false);

        // ---------- sistem ----------
        Schema::create('sync_ops', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('business_id')->index();
            $t->uuid('device_id')->index();
            $t->uuid('user_id')->nullable();
            $t->string('type', 30);
            $t->string('status', 10); // ok, ditolak
            $t->json('payload');
            $t->json('result')->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->uuid('business_id');
            $t->uuid('outlet_id')->nullable();
            $t->uuid('user_id')->nullable();
            $t->uuid('approver_id')->nullable();
            $t->uuid('device_id')->nullable();
            $t->string('action', 40);
            $t->string('subject_type', 30)->nullable();
            $t->uuid('subject_id')->nullable();
            $t->string('summary', 500);
            $t->json('data')->nullable();
            $t->boolean('warn')->default(false);
            $t->dateTime('happened_at');
            $t->index(['business_id', 'happened_at']);
        });
        $this->make('webhooks', function (Blueprint $t) {
            $t->string('url', 500);
            $t->json('events');
            $t->text('secret');
            $t->boolean('active')->default(true);
        }, false);
        Schema::create('webhook_deliveries', function (Blueprint $t) {
            $t->id();
            $t->uuid('business_id')->index();
            $t->uuid('webhook_id')->index();
            $t->string('event', 40);
            $t->json('payload');
            $t->unsignedInteger('attempts')->default(0);
            $t->string('status', 10)->default('antre'); // antre, terkirim, gagal
            $t->string('last_error')->nullable();
            $t->dateTime('next_at')->index();
            $t->timestamps();
        });
        Schema::create('counters', function (Blueprint $t) {
            $t->uuid('business_id');
            $t->string('name', 60);
            $t->unsignedBigInteger('value')->default(0);
            $t->primary(['business_id', 'name']);
        });
    }

    public function down(): void
    {
        foreach (['counters', 'webhook_deliveries', 'webhooks', 'audit_logs', 'sync_ops', 'bank_lines', 'expenses', 'journal_lines', 'journals', 'accounts',
            'sales_targets', 'payrolls', 'work_schedules', 'attendances', 'payment_intents', 'refunds', 'payments', 'order_items', 'orders', 'cash_moves', 'shifts',
            'bookings', 'dining_tables', 'feedbacks', 'gift_cards', 'vouchers', 'promos', 'customer_packages', 'customer_ledger', 'customers', 'customer_tiers',
            'stock_docs', 'purchases', 'suppliers', 'serials', 'stock_batches', 'stock_movements', 'stocks', 'products', 'modifier_groups', 'price_levels', 'stations',
            'categories', 'tokens', 'devices', 'users', 'roles', 'outlets', 'businesses'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
