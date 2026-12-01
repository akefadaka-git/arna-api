<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('corporate_site_layout_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('layout_id')->constrained('corporate_site_layouts')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->json('config');
            $table->unsignedBigInteger('published_by')->nullable()->index();
            $table->timestamp('published_at');
            $table->timestamps();
            $table->unique(['layout_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('corporate_site_layout_revisions');
    }
};
