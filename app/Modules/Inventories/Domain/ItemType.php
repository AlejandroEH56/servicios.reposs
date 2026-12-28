<?php

namespace App\Modules\Inventories\Domain;

enum ItemType: string
{
    case Equipment = 'EQUIPO';
    case Material = 'MATERIAL';
    case Reagent = 'REACTIVO';
    case Software = 'SOFTWARE';
    case Infrastructure = 'INFRAESTRUCTURA';

    public function block(): string
    {
        return strtolower($this->name);
    }

    /** @return array<string,string> */
    public function fields(): array
    {
        return match ($this) {
            self::Equipment => ['assetTag' => 'etiqueta_activo', 'condition' => 'nombre_condicion', 'maintenanceOn' => 'fecha_proximo_mantenimiento'],
            self::Material => ['minimum' => 'existencia_minima', 'reorder' => 'punto_reorden'],
            self::Reagent => ['cas' => 'numero_cas', 'concentration' => 'concentracion', 'hazard' => 'clase_peligro', 'lot' => 'numero_lote', 'minimum' => 'existencia_minima'],
            self::Software => ['licenseType' => 'tipo_licencia', 'seats' => 'numero_licencias', 'supplier' => 'nombre_proveedor'],
            self::Infrastructure => ['systemType' => 'tipo_sistema', 'specification' => 'especificacion_tecnica'],
        };
    }
}
