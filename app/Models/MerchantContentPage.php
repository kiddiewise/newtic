<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
final class MerchantContentPage extends Model {
    protected $fillable=['slug','title','body','is_published'];
    protected $casts=['is_published'=>'boolean'];
}
