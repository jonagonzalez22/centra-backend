<?php

namespace Database\Seeders;

use App\Models\Feature;
use Illuminate\Database\Seeder;

class FeatureSeeder extends Seeder
{
    public function run(): void
    {
        $features = [
            ['code' => 'pos', 'name' => 'Punto de Venta', 'description' => 'Acceso al módulo de cajas y ventas diarias.'],
            ['code' => 'inventory', 'name' => 'Gestión de Stock', 'description' => 'Administración de productos y existencias.'],
            ['code' => 'reports', 'name' => 'Informes', 'description' => 'Centro de informes y métricas de negocio.'],
            ['code' => 'deliveries', 'name' => 'Logística y Reparto', 'description' => 'Gestión de rutas, entregas y repartos.'],
            ['code' => 'route_mapping', 'name' => 'Hoja de Rutas', 'description' => 'Armado automático de rutas por mapas.'],
            ['code' => 'messaging', 'name' => 'Central de Mensajería', 'description' => 'Envío de notificaciones a clientes.'],
            ['code' => 'multi_user', 'name' => 'Multi-Usuario', 'description' => 'Creación de múltiples cuentas de empleados.'],
            ['code' => 'customers', 'name' => 'Clientes', 'description' => 'Gestión del módulo de clientes.'],
            ['code' => 'store_settings', 'name' => 'Configuraciones de tienda', 'description' => 'Acceso a las configuraciones operativas propias de una tienda.'],
            ['code' => 'payment_methods', 'name' => 'Métodos de pago', 'description' => 'Modulo para metodos de pagos.'],
            ['code' => 'orders', 'name' => 'Pedidos', 'description' => 'Gestión comercial de pedidos.'],
            ['code' => 'budgets', 'name' => 'Presupuestos', 'description' => 'Gestión comercial de presupuestos.'],
            ['code' => 'geography', 'name' => 'Geografia', 'description' => 'Data referente a la geografia.'],
            ['code' => 'categories', 'name' => 'Categorias', 'description' => 'Categoría de los productos.'],
            ['code' => 'cash', 'name' => 'Caja', 'description' => 'Modulos de caja.'],
            ['code' => 'financial_incidents', 'name' => 'Incidencias financieras', 'description' => 'Seguimiento administrativo de faltantes de caja y cobranzas rechazadas.'],
            ['code' => 'purchases', 'name' => 'Compras', 'description' => 'Gestión de proveedores y futuras compras.'],
        ];

        foreach ($features as $feature) {
            Feature::updateOrCreate(['code' => $feature['code']], $feature);
        }
    }
}
