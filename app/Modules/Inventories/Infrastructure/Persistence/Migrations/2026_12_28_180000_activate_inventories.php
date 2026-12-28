<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function id(Blueprint $table, string $field = 'id'): ColumnDefinition
    {
        return $table->char($field, 26)->charset('ascii')->collation(DB::getDriverName() === 'sqlite' ? 'BINARY' : 'ascii_bin');
    }

    public function up(): void
    {
        $details = [
            'equipo' => ['etiqueta_activo' => 100, 'nombre_condicion' => 80, 'fecha_proximo_mantenimiento' => 'date'],
            'material' => ['existencia_minima' => 'decimal', 'punto_reorden' => 'decimal'],
            'reactivo' => ['numero_cas' => 40, 'concentracion' => 80, 'clase_peligro' => 100, 'numero_lote' => 100, 'existencia_minima' => 'decimal'],
            'software' => ['tipo_licencia' => 80, 'numero_licencias' => 'int', 'nombre_proveedor' => 160, 'clave_licencia_cifrada' => 'text'],
            'infraestructura' => ['tipo_sistema' => 100, 'especificacion_tecnica' => 'text'],
        ];
        foreach (['inventarios', 'articulos', 'ubicaciones', 'permisos_acceso', 'movimientos', 'detalles_corte_mensual', ...array_map(fn ($type) => 'detalles_'.$type, array_keys($details))] as $suffix) {
            $name = 'inventario_'.$suffix;
            if (Schema::hasTable($name) && DB::table($name)->exists()) {
                throw new RuntimeException('Populated inventory baseline requires reconciliation before adoption.');
            }
        }
        if (! Schema::hasTable('inventario_detalles_corte_mensual')) {
            Schema::create('inventario_detalles_corte_mensual', function (Blueprint $t): void {
                $this->id($t)->primary();
                $this->id($t, 'id_corte');
                $this->id($t, 'id_articulo');
                $t->string('tipo_articulo_instantanea', 30);
                $t->string('nombre_instantanea');
                $t->decimal('cantidad_instantanea', 18, 4);
                $t->string('unidad_instantanea', 30);
                $t->char('clase_abc', 1)->nullable();
                $t->json('datos_instantanea')->nullable();
                $t->unique(['id_corte', 'id_articulo'], 'uq_inventario_corte_articulo');
            });
        } else {
            DB::statement('ALTER TABLE inventario_detalles_corte_mensual MODIFY id CHAR(26) CHARACTER SET ascii COLLATE ascii_bin NOT NULL');
        }
        if (! Schema::hasTable('inventario_inventarios')) {
            Schema::create('inventario_inventarios', function (Blueprint $t): void {
                $this->id($t)->primary();
                $this->id($t, 'id_laboratorio')->unique();
                $this->id($t, 'id_identidad_inicializador');
                $t->enum('estado', ['ACTIVO', 'CONGELADO', 'ARCHIVADO']);
                $t->dateTime('inicializado_en', 6);
                $t->dateTime('creado_en', 6);
                $t->dateTime('actualizado_en', 6);
            });
        }
        if (! Schema::hasTable('inventario_ubicaciones')) {
            Schema::create('inventario_ubicaciones', function (Blueprint $t): void {
                $this->id($t)->primary();
                $this->id($t, 'id_inventario');
                $this->id($t, 'id_padre')->nullable();
                $this->id($t, 'alcance_padre')->storedAs("COALESCE(id_padre, '00000000000000000000000000')");
                $t->string('nombre', 160);
                $t->string('nombre_normalizado', 160);
                $t->string('tipo_ubicacion', 40);
                $t->boolean('activo')->default(true);
                $t->dateTime('creado_en', 6);
                $t->dateTime('actualizado_en', 6);
                $t->unique(['id_inventario', 'alcance_padre', 'nombre_normalizado'], 'uq_inventario_ubicacion_hermano');
                $t->foreign('id_inventario')->references('id')->on('inventario_inventarios');
                $t->foreign('id_padre')->references('id')->on('inventario_ubicaciones');
            });
        }
        if (! Schema::hasTable('inventario_articulos')) {
            Schema::create('inventario_articulos', function (Blueprint $t): void {
                $this->id($t)->primary();
                $this->id($t, 'id_inventario');
                $this->id($t, 'id_ubicacion')->nullable();
                $t->enum('tipo_articulo', ['EQUIPO', 'MATERIAL', 'REACTIVO', 'SOFTWARE', 'INFRAESTRUCTURA']);
                $t->string('codigo_inventario', 80)->nullable();
                $t->string('nombre');
                $t->text('descripcion')->nullable();
                $t->string('marca', 120)->nullable();
                $t->string('modelo', 120)->nullable();
                $t->string('numero_serie', 160)->nullable();
                $t->decimal('cantidad', 18, 4);
                $t->string('codigo_unidad', 30);
                $t->enum('estado', ['ACTIVO', 'EXISTENCIA_BAJA', 'CADUCADO', 'MANTENIMIENTO', 'DANADO', 'AGOTADO', 'RETIRADO']);
                $t->date('fecha_adquisicion')->nullable();
                $t->date('fecha_caducidad')->nullable();
                $t->unsignedInteger('version')->default(1);
                $t->dateTime('creado_en', 6);
                $t->dateTime('actualizado_en', 6);
                $t->dateTime('retirado_en', 6)->nullable();
                $t->unique(['id_inventario', 'codigo_inventario'], 'uq_inventario_articulo_codigo');
                $t->index(['id_inventario', 'tipo_articulo', 'estado'], 'idx_inventario_articulo_tipo_estado');
                $t->foreign('id_inventario')->references('id')->on('inventario_inventarios');
                $t->foreign('id_ubicacion')->references('id')->on('inventario_ubicaciones');
            });
        }
        Schema::table('inventario_articulos', fn (Blueprint $t) => $t->unique('numero_serie', 'uq_inventario_serie'));
        foreach ($details as $type => $fields) {
            $name = 'inventario_detalles_'.$type;
            if (! Schema::hasTable($name)) {
                Schema::create($name, function (Blueprint $t) use ($type, $fields): void {
                    $this->id($t, 'id_articulo')->primary();
                    $t->foreign('id_articulo')->references('id')->on('inventario_articulos');
                    foreach ($fields as $column => $kind) {
                        (match ($kind) {
                            'date' => $t->date($column),'decimal' => $t->decimal($column, 18, 4),'int' => $t->unsignedInteger($column),
                            'text' => $t->text($column),default => $t->string($column, $kind),
                        })->nullable();
                    }
                    if ($type === 'equipo') {
                        $t->unique('etiqueta_activo');
                    }
                });
            }
        }
        if (! Schema::hasTable('inventario_permisos_acceso')) {
            Schema::create('inventario_permisos_acceso', function (Blueprint $t): void {
                $this->id($t)->primary();
                foreach (['id_laboratorio', 'id_identidad', 'id_identidad_otorgante'] as $column) {
                    $this->id($t, $column);
                }
                $t->enum('nivel_acceso', ['LECTOR', 'EDITOR', 'ADMIN']);
                $t->boolean('activo');
                $t->dateTime('otorgado_en', 6);
                $t->dateTime('revocado_en', 6)->nullable();
                $t->unique(['id_laboratorio', 'id_identidad'], 'uq_inventario_acceso');
            });
        }
        foreach (['inventario_permisos_acceso', 'inventario_ubicaciones'] as $name) {
            Schema::table($name, fn (Blueprint $t) => $t->unsignedInteger('version')->default(1));
        }
        if (! Schema::hasTable('inventario_movimientos')) {
            Schema::create('inventario_movimientos', function (Blueprint $t): void {
                $this->id($t)->primary();
                $this->id($t, 'id_articulo');
                $this->id($t, 'id_identidad_actor');
                $this->id($t, 'id_ubicacion_origen')->nullable();
                $this->id($t, 'id_ubicacion_destino')->nullable();
                $t->string('tipo_movimiento', 40);
                $t->decimal('variacion_cantidad', 18, 4)->nullable();
                $t->string('motivo', 500)->nullable();
                $t->dateTime('ocurrido_en', 6);
                $t->json('metadatos')->nullable();
                $t->foreign('id_articulo')->references('id')->on('inventario_articulos');
            });
        }
        Schema::create('inventario_controles', fn (Blueprint $t) => $t->string('codigo', 32)->primary());
        DB::table('inventario_controles')->insert(['codigo' => 'WRITER']);
        Schema::create('inventario_claves_idempotencia', function (Blueprint $t): void {
            $t->char('clave',64)->primary();
            $t->char('hash_solicitud',64);
            $t->longText('cuerpo_respuesta');
            $t->dateTime('expira_en',6);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Inventory requires verified recovery or roll-forward.');
    }
};
