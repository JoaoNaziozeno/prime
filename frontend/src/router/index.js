import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '../stores/auth'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    {
      path: '/login',
      name: 'login',
      component: () => import('../pages/Login.vue'),
      meta: { guest: true }
    },
    {
      path: '/',
      redirect: '/dashboard'
    },
    {
      path: '/dashboard',
      name: 'dashboard',
      component: () => import('../pages/Dashboard.vue'),
      meta: { requiresAuth: true }
    },
    {
      path: '/customers',
      name: 'customers',
      component: () => import('../pages/Customers.vue'),
      meta: { requiresAuth: true }
    },
    {
      path: '/vehicles',
      name: 'vehicles',
      component: () => import('../pages/Vehicles.vue'),
      meta: { requiresAuth: true }
    },
    {
      path: '/orders',
      name: 'orders',
      component: () => import('../pages/Orders.vue'),
      meta: { requiresAuth: true }
    },
    {
      path: '/orders/:id',
      name: 'order-detail',
      component: () => import('../pages/OrderDetail.vue'),
      meta: { requiresAuth: true }
    },
    {
      // Página pública do cliente (link enviado pelo WhatsApp): sem login e sem Sidebar
      path: '/orcamento/:tenant/:token',
      name: 'quote-approval',
      component: () => import('../pages/QuoteApproval.vue'),
      meta: { public: true }
    },
    {
      // Página pública de convite da equipe (criar senha própria)
      path: '/convite/:tenant/:token',
      name: 'invite-accept',
      component: () => import('../pages/InviteAccept.vue'),
      meta: { public: true }
    },
    {
      // Módulo Plataforma: cadastro de oficinas e super administradores
      path: '/plataforma',
      name: 'platform',
      component: () => import('../pages/Platform.vue'),
      meta: { requiresAuth: true, requiresSuperAdmin: true }
    },
    {
      path: '/services',
      name: 'services',
      component: () => import('../pages/Services.vue'),
      meta: { requiresAuth: true }
    },
    {
      path: '/products',
      name: 'products',
      component: () => import('../pages/Products.vue'),
      meta: { requiresAuth: true }
    },
    {
      path: '/team',
      name: 'team',
      component: () => import('../pages/Team.vue'),
      meta: { requiresAuth: true }
    },
    {
      path: '/employees',
      redirect: '/team'
    },
    {
      path: '/cash',
      name: 'cash',
      component: () => import('../pages/CashManagement.vue'),
      meta: { requiresAuth: true }
    },
    {
      path: '/settings',
      name: 'settings',
      component: () => import('../pages/Settings.vue'),
      meta: { requiresAuth: true }
    },
    {
      path: '/users',
      redirect: '/team'
    }
  ]
})

// Guarda global de rotas para verificar login
router.beforeEach((to) => {
  const authStore = useAuthStore()

  // Se a rota requer autenticação e o usuário não está logado
  if (to.meta.requiresAuth && !authStore.isAuthenticated) {
    return { name: 'login' }
  }

  if (to.meta.requiresSuperAdmin && !authStore.isSuperAdmin) {
    return { name: 'dashboard' }
  }

  // Se o usuário está logado e tenta ir para a tela de login
  if (to.meta.guest && authStore.isAuthenticated) {
    return { name: 'dashboard' }
  }
})

export default router
