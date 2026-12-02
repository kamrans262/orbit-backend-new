<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('circles',function(Blueprint $t){$t->string('visibility',10)->default('private');$t->index(['visibility','archived_at'],'circles_public_discovery_idx');});
        Schema::table('plans',function(Blueprint $t){$t->string('visibility',10)->default('private');$t->index(['visibility','status','starts_at'],'plans_public_discovery_idx');});
    }
    public function down(): void {
        Schema::table('circles',function(Blueprint $t){$t->dropIndex('circles_public_discovery_idx');$t->dropColumn('visibility');});
        Schema::table('plans',function(Blueprint $t){$t->dropIndex('plans_public_discovery_idx');$t->dropColumn('visibility');});
    }
};
