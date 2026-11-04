import axios from 'axios'

const client = axios.create({
  baseURL: import.meta.env.VITE_API_URL || 'http://localhost:8000/api',
  headers: {
    'Content-Type': 'application/json',
    Accept: 'application/json',
  },
})

export const publicInviteService = {
  getInvite(tenantSlug, token) {
    return client.get(`/public/invites/${token}`, {
      headers: { 'X-Tenant': tenantSlug },
    })
  },

  acceptInvite(tenantSlug, token, payload) {
    return client.post(`/public/invites/${token}/accept`, payload, {
      headers: { 'X-Tenant': tenantSlug },
    })
  },
}

