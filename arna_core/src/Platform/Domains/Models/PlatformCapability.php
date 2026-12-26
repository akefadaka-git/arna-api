<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Platform\Domains\Models;
use Illuminate\Database\Eloquent\Model;
final class PlatformCapability extends Model
{
    protected $table = 'platform_capabilities';
    protected $fillable = ['capability_key','name_en','description','implementation_state','metadata'];
    protected function casts(): array { return ['metadata'=>'array']; }
}
