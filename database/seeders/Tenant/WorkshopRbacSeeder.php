<?php

namespace Database\Seeders\Tenant;

use App\Models\Tenant\Permission;
use App\Models\Tenant\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

class WorkshopRbacSeeder extends Seeder
{
    public const ROLE_OWNER = 'Dono';
    public const ROLE_COUNTER = 'Balcão';
    public const ROLE_MECHANIC = 'Mecânico';

    public const PERMISSIONS = [
        'orders.view' => 'Visualizar todas as ordens de serviço',
        'orders.view_assigned' => 'Visualizar ordens de serviço atribuídas',
        'orders.create' => 'Criar ordens de serviço e orçamentos',
        'orders.update' => 'Editar todas as ordens de serviço e orçamentos',
        'orders.update_assigned' => 'Atualizar ordens de serviço atribuídas',
        'orders.delete' => 'Excluir ordens de serviço',
        'orders.approve' => 'Aprovar orçamentos',
        'orders.start' => 'Iniciar execução de ordens de serviço',
        'orders.complete' => 'Concluir ordens de serviço',
        'orders.cancel' => 'Cancelar ordens de serviço',
        'orders.hold' => 'Pausar ordens de serviço',
        'orders.resume' => 'Retomar ordens de serviço',
        'order_service_lines.view' => 'Visualizar linhas de serviço',
        'order_service_lines.create' => 'Adicionar serviços na OS',
        'order_service_lines.update' => 'Editar linhas de serviço',
        'order_service_lines.update_assigned' => 'Atualizar linhas de serviço atribuídas',
        'order_service_lines.delete' => 'Remover serviços da OS',
        'order_service_lines.start' => 'Iniciar serviço na OS',
        'order_service_lines.complete' => 'Concluir serviço na OS',
        'order_service_lines.cancel' => 'Cancelar serviço na OS',
        'order_product_lines.view' => 'Visualizar peças na OS',
        'order_product_lines.create' => 'Adicionar peças na OS',
        'order_product_lines.update' => 'Editar peças na OS',
        'order_product_lines.delete' => 'Remover peças da OS',
        'customers.view' => 'Visualizar clientes',
        'customers.create' => 'Cadastrar clientes',
        'customers.update' => 'Editar clientes',
        'customers.delete' => 'Excluir clientes',
        'vehicles.view' => 'Visualizar veículos',
        'vehicles.create' => 'Cadastrar veículos',
        'vehicles.update' => 'Editar veículos',
        'vehicles.delete' => 'Excluir veículos',
        'products.view' => 'Visualizar catálogo de peças/produtos',
        'products.manage' => 'Gerenciar produtos e estoque',
        'services.view' => 'Visualizar catálogo de serviços',
        'services.manage' => 'Gerenciar serviços',
        'cash.view' => 'Visualizar caixa',
        'cash.manage' => 'Operar caixa',
        'financial.view_cost' => 'Visualizar preço de custo e margem de lucro',
        'team.manage' => 'Gerenciar equipe e acessos',
        'settings.manage' => 'Gerenciar configurações da oficina',
    ];

    public const COUNTER_PERMISSIONS = [
        'orders.view',
        'orders.create',
        'orders.update',
        'orders.approve',
        'orders.start',
        'orders.complete',
        'orders.cancel',
        'orders.hold',
        'orders.resume',
        'order_service_lines.view',
        'order_service_lines.create',
        'order_service_lines.update',
        'order_service_lines.delete',
        'order_service_lines.start',
        'order_service_lines.complete',
        'order_service_lines.cancel',
        'order_product_lines.view',
        'order_product_lines.create',
        'order_product_lines.update',
        'order_product_lines.delete',
        'customers.view',
        'customers.create',
        'customers.update',
        'vehicles.view',
        'vehicles.create',
        'vehicles.update',
        'products.view',
        'services.view',
        'cash.view',
        'cash.manage',
    ];

    public const MECHANIC_PERMISSIONS = [
        'orders.view_assigned',
        'orders.update_assigned',
        'order_service_lines.view',
        'order_service_lines.update_assigned',
        'order_service_lines.start',
        'order_service_lines.complete',
        'order_product_lines.view',
        'products.view',
        'services.view',
    ];

    public static function ensureSeeded(): void
    {
        if (
            !Schema::connection('tenant')->hasTable('roles') ||
            !Schema::connection('tenant')->hasTable('permissions') ||
            !Schema::connection('tenant')->hasTable('role_permission')
        ) {
            return;
        }

        (new self())->run();
    }

    public function run(): void
    {
        $permissionMap = [];

        foreach (self::PERMISSIONS as $name => $description) {
            $perm = Permission::updateOrCreate(
                ['name' => $name],
                ['description' => $description]
            );
            $permissionMap[$name] = $perm->id;
        }

        $ownerRole = Role::updateOrCreate(
            ['name' => self::ROLE_OWNER],
            ['description' => 'Acesso total a todas as áreas, custos, margens, equipe e configurações']
        );
        $ownerRole->permissions()->sync(array_values($permissionMap));

        $counterRole = Role::updateOrCreate(
            ['name' => self::ROLE_COUNTER],
            ['description' => 'OS, orçamentos, clientes, veículos e caixa; sem custo/margem, sem equipe e sem configurações']
        );
        $counterIds = array_values(array_intersect_key($permissionMap, array_flip(self::COUNTER_PERMISSIONS)));
        $counterRole->permissions()->sync($counterIds);

        $mechanicRole = Role::updateOrCreate(
            ['name' => self::ROLE_MECHANIC],
            ['description' => 'Visualiza e atualiza apenas as OS e linhas atribuídas a ele; sem custo/margem e sem caixa']
        );
        $mechanicIds = array_values(array_intersect_key($permissionMap, array_flip(self::MECHANIC_PERMISSIONS)));
        $mechanicRole->permissions()->sync($mechanicIds);
    }
}

