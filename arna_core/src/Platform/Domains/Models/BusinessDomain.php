<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Platform\Domains\Models;
use Illuminate\Database\Eloquent\Model;
final class BusinessDomain extends Model
{
    protected $table = 'business_domains';
    protected $fillable = ['domain_code','slug','name_en','description','catalogue_version','implementation_state','metadata'];
    protected function casts(): array { return ['metadata'=>'array']; }
}
