<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 18 (docs/PHASE_18_PLAN.md B): announcements become the dynamic banners and promotions. `placement` says where the clients
 * show one (card in the list and dashboard, banner across the top, popup once); an optional https link with its label (en + hi).
 * Existing announcements stay cards with no link. Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->string('placement', 10)->default('card')->after('priority')->comment('card | banner | popup');
            $table->string('link_url', 500)->nullable()->after('body_hi')->comment('https only');
            $table->string('link_label_en', 60)->nullable()->after('link_url');
            $table->string('link_label_hi', 60)->nullable()->after('link_label_en');
        });
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropColumn(['placement', 'link_url', 'link_label_en', 'link_label_hi']);
        });
    }
};
