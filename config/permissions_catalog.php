<?php

return [
    'Pedidos' => [
        ['name' => 'orders.view', 'label' => 'Ver'],
        ['name' => 'orders.create', 'label' => 'Crear'],
        ['name' => 'orders.edit', 'label' => 'Editar'],
        ['name' => 'orders.cancel', 'label' => 'Cancelar'],
        ['name' => 'orders.collect', 'label' => 'Registrar pagos'],
    ],
    'Presupuestos' => [
        ['name' => 'budgets.view', 'label' => 'Ver'],
        ['name' => 'budgets.create', 'label' => 'Crear'],
        ['name' => 'budgets.update', 'label' => 'Editar'],
        ['name' => 'budgets.issue', 'label' => 'Emitir'],
        ['name' => 'budgets.cancel', 'label' => 'Cancelar'],
        ['name' => 'budgets.convert', 'label' => 'Convertir'],
        ['name' => 'budgets.print', 'label' => 'Imprimir'],
        ['name' => 'budgets.override_expiration', 'label' => 'Autorizar vencidos'],
    ],
    'Punto de Venta' => [
        ['name' => 'pos.view', 'label' => 'Ver'],
        ['name' => 'pos.create', 'label' => 'Registrar operaciones'],
    ],
    'Informes' => [
        ['name' => 'reports.view', 'label' => 'Ver informes'],
    ],
    'Compras' => [
        ['name' => 'purchases.view', 'label' => 'Ver'],
        ['name' => 'purchases.create', 'label' => 'Crear'],
        ['name' => 'purchases.edit', 'label' => 'Editar'],
        ['name' => 'purchases.receive', 'label' => 'Registrar recepciones'],
        ['name' => 'purchases.close', 'label' => 'Cerrar compras parciales'],
        ['name' => 'purchases.cancel', 'label' => 'Cancelar'],
    ],
    'Historial de ventas' => [
        ['name' => 'sales_history.view', 'label' => 'Ver historial de ventas'],
        ['name' => 'sales_history.print', 'label' => 'Reimprimir comprobantes'],
    ],
    'Ventas' => [
        ['name' => 'sales.cancel', 'label' => 'Cancelar ventas'],
    ],
    'Listas de precios' => [
        ['name' => 'price_lists.view', 'label' => 'Ver'],
        ['name' => 'price_lists.create', 'label' => 'Crear'],
        ['name' => 'price_lists.edit', 'label' => 'Editar'],
        ['name' => 'price_lists.delete', 'label' => 'Eliminar'],
        ['name' => 'price_lists.export', 'label' => 'Exportar'],
    ],
    'Inventario' => [
        ['name' => 'inventory.view', 'label' => 'Ver'],
        ['name' => 'inventory.create', 'label' => 'Crear'],
        ['name' => 'inventory.edit', 'label' => 'Editar'],
        ['name' => 'inventory.adjust', 'label' => 'Ajustar'],
        ['name' => 'inventory.delete', 'label' => 'Eliminar'],
    ],
    'Categorías' => [
        ['name' => 'categories.view', 'label' => 'Ver'],
        ['name' => 'categories.create', 'label' => 'Crear'],
        ['name' => 'categories.edit', 'label' => 'Editar'],
        ['name' => 'categories.delete', 'label' => 'Eliminar'],
    ],
    'Marcas' => [
        ['name' => 'brands.view', 'label' => 'Ver'],
        ['name' => 'brands.create', 'label' => 'Crear'],
        ['name' => 'brands.edit', 'label' => 'Editar'],
        ['name' => 'brands.delete', 'label' => 'Eliminar'],
    ],
    'Proveedores' => [
        ['name' => 'suppliers.view', 'label' => 'Ver'],
        ['name' => 'suppliers.create', 'label' => 'Crear'],
        ['name' => 'suppliers.edit', 'label' => 'Editar'],
        ['name' => 'suppliers.delete', 'label' => 'Eliminar'],
    ],
    'Clientes' => [
        ['name' => 'customers.view', 'label' => 'Ver'],
        ['name' => 'customers.create', 'label' => 'Crear'],
        ['name' => 'customers.edit', 'label' => 'Editar'],
        ['name' => 'customers.delete', 'label' => 'Eliminar'],
    ],
    'Direcciones de Clientes' => [
        ['name' => 'customer_addresses.view', 'label' => 'Ver'],
        ['name' => 'customer_addresses.create', 'label' => 'Crear'],
        ['name' => 'customer_addresses.edit', 'label' => 'Editar'],
        ['name' => 'customer_addresses.delete', 'label' => 'Eliminar'],
    ],
    'Contactos de Clientes' => [
        ['name' => 'customer_contacts.view', 'label' => 'Ver'],
        ['name' => 'customer_contacts.create', 'label' => 'Crear'],
        ['name' => 'customer_contacts.edit', 'label' => 'Editar'],
        ['name' => 'customer_contacts.delete', 'label' => 'Eliminar'],
    ],
    'Caja' => [
        ['name' => 'cash.view', 'label' => 'Ver'],
        ['name' => 'cash.open', 'label' => 'Abrir'],
        ['name' => 'cash.submit', 'label' => 'Enviar a arqueo'],
        ['name' => 'cash.close', 'label' => 'Cerrar'],
        ['name' => 'financial_incidents.view', 'label' => 'Ver incidencias financieras'],
        ['name' => 'financial_incidents.manage', 'label' => 'Gestionar incidencias financieras'],
    ],
    'Pagos recibidos' => [
        ['name' => 'payments.view', 'label' => 'Ver pagos recibidos'],
        ['name' => 'payments.reverse', 'label' => 'Anular pagos recibidos'],
    ],
    'Métodos de pago' => [
        ['name' => 'store_payment_methods.view', 'label' => 'Ver'],
        ['name' => 'store_payment_methods.configure', 'label' => 'Configurar'],
    ],
    'Usuarios' => [
        ['name' => 'store_users.view', 'label' => 'Ver'],
        ['name' => 'store_users.create', 'label' => 'Crear'],
        ['name' => 'store_users.edit', 'label' => 'Editar'],
        ['name' => 'store_users.delete', 'label' => 'Eliminar'],
    ],
    'Geografía' => [
        ['name' => 'geography.view', 'label' => 'Ver'],
    ],
    'Vehículos' => [
        ['name' => 'vehicles.view', 'label' => 'Ver'],
        ['name' => 'vehicles.create', 'label' => 'Crear'],
        ['name' => 'vehicles.edit', 'label' => 'Editar'],
        ['name' => 'vehicles.delete', 'label' => 'Eliminar'],
    ],
    'Conductores' => [
        ['name' => 'drivers.view', 'label' => 'Ver'],
    ],
    'Logística y Reparto' => [
        ['name' => 'logistics.routes.view', 'label' => 'Ver rutas'],
        ['name' => 'logistics.routes.manage', 'label' => 'Gestionar rutas'],
        ['name' => 'logistics.routes.plan', 'label' => 'Planificar rutas'],
        ['name' => 'logistics.routes.revert', 'label' => 'Revertir rutas'],
        ['name' => 'logistics.routes.cancel', 'label' => 'Cancelar rutas'],
        ['name' => 'logistics.routes.load', 'label' => 'Confirmar carga'],
        ['name' => 'logistics.routes.dispatch', 'label' => 'Despachar ruta'],
        ['name' => 'logistics.routes.reconcile', 'label' => 'Conciliar ruta'],
    ],
];
