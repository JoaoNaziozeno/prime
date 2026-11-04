import api from './api'

export const teamService = {
  list(params = {}) {
    return api.get('/employees', { params })
  },

  get(id) {
    return api.get(`/employees/${id}`)
  },

  create(payload) {
    return api.post('/employees', payload)
  },

  update(id, payload) {
    return api.put(`/employees/${id}`, payload)
  },

  inactivate(id) {
    return api.delete(`/employees/${id}`)
  },

  generateInvite(id, payload = {}) {
    return api.post(`/employees/${id}/invite`, payload)
  },
}

export default teamService

