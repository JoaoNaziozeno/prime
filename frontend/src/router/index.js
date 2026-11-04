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
      path: '/employees',
      name: 'employees',
      component: () => import('../pages/Employees.vue'),
      meta: { requiresAuth: true }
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
      name: 'users',
      component: () => import('../pages/Users.vue'),
      meta: { requiresAuth: true }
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

  // Se o usuário está logado e tenta ir para a tela de login
  if (to.meta.guest && authStore.isAuthenticated) {
    return { name: 'dashboard' }
  }
})

export default router
