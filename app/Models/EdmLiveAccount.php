<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

final class EdmLiveAccount extends Model
{
    protected $table='edm_live_accounts';
    protected $guarded=['id'];
    protected $hidden=['username','password','profile','template','revision'];
    protected $casts=['username'=>'encrypted','password'=>'encrypted','profile'=>'encrypted:array','template'=>'encrypted','active'=>'boolean','verified_at'=>'datetime'];
}
