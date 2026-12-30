<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    use HasFactory, Notifiable, HasUuids;

    /**
     * Define que el tipo de clave primaria es un string (UUID).
     */
    protected $keyType = 'string';
    public $incrementing = false;

    /**
     * Atributos asignables de forma masiva.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'id_number',
        'phone',
        'address',
        'password',
        'role',
        'is_active',
        'must_change_password',
        'password_changed_at',
    ];

    /**
     * Atributos ocultos en la serialización JSON.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Casteo nativo de atributos con soporte UTC absoluto y booleanos estrictos.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at'    => 'datetime',
            'password_changed_at'  => 'datetime',
            'is_active'            => 'boolean',
            'must_change_password' => 'boolean',
            'password'             => 'hashed',
        ];
    }

    /**
     * Obtener el identificador que se almacenará en el claim 'sub' del JWT.
     */
    public function getJWTIdentifier(): mixed
    {
        return $this->getKey();
    }

    /**
     * Retornar claims personalizados del JWT.
     */
    public function getJWTCustomClaims(): array
    {
        return [];
    }
}
