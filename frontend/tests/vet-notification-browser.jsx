import { createRoot } from 'react-dom/client'
import { MemoryRouter } from 'react-router-dom'
import VetDashboard from '../src/pages/vet/Dashboard'
import AdminLayout from '../src/components/AdminLayout'
import api from '../src/api/axios'
import { setAuth } from '../src/utils/auth'
import { SAN_JOSE_CENTER } from '../src/constants/sanJoseBoundary'
import '../src/index.css'

// Notification payloads come from the real controller against isolated SQLite
// fixtures. No production account, application database or remote API is used.
const responses = await (await fetch('/__vet-notification-fixture')).json()
const root = createRoot(document.querySelector('#root'))
const passed = [], errors = [], calls = []
window.addEventListener('error', event => errors.push(event.message))
window.addEventListener('unhandledrejection', event => errors.push(String(event.reason)))
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms))
const assert = (condition, message) => { if (!condition) throw Error(message) }
const wait = async predicate => { for (let i = 0; i < 250; i++) { if (predicate()) return; await sleep(20) } throw Error('Notification fixture timed out') }
let role = 'vet', key = 0
const farms = ['Calansayan Poultry Farm', 'Aya Poultry Farm'].map((farm_name, index) => ({ id: index + 1, farm_name, latitude: SAN_JOSE_CENTER[0] + index * .005, longitude: SAN_JOSE_CENTER[1] + index * .007 }))
api.defaults.adapter = async config => {
  calls.push({ method: config.method, url: config.url })
  assert(config.method === 'get', 'Read-only browser review')
  const response = data => ({ data, status: 200, statusText: 'OK', headers: {}, config })
  if (config.url === '/notifications') return response(structuredClone(responses[role]))
  if (config.url === '/vet/dashboard') return response({ data: { vet_name: 'Local Review', total_farms: farms.length } })
  if (config.url === '/vet/farms') return response({ data: farms })
  if (config.url === '/vet/vaccination-requests') return response({ data: { scheduled: farms.map((farm, index) => ({ id: index + 1, farm_id: farm.id, farm_name: farm.farm_name, service_type: `${index ? 'Blood Test' : 'Farm Biosecurity'} Request`, status: 'Pending' })) } })
  throw Error(`Unexpected notification fixture request: ${config.url}`)
}
const bell = () => document.querySelector('button[aria-label="Notifications"]')
const items = () => [...document.querySelectorAll('[aria-label="Notification items"] .agb-dropdown-option')]
const tab = text => [...document.querySelectorAll('.agb-ui-tab')].find(node => node.textContent === text)
async function render(nextRole = 'vet') {
  root.render(null); await wait(() => !document.querySelector('#root').childElementCount)
  role = nextRole
  setAuth('synthetic-notification-token', { id: responses[role].data[0].user_id, role, name: 'Local Review' })
  root.render(<MemoryRouter key={++key} initialEntries={[role === 'vet' ? '/vet/dashboard' : '/superadmin/dashboard']}>
    {role === 'vet' ? <VetDashboard /> : <AdminLayout><h1>Dashboard</h1></AdminLayout>}
  </MemoryRouter>)
  await wait(bell); bell().click(); await wait(() => items().length === responses[role].data.length)
}
window.vetNotificationPreview = async (view = 'all') => {
  await render()
  if (view === 'unread') { tab('Unread (2)').click(); await wait(() => items().length === 2) }
  await sleep(150)
}
try {
  await render()
  assert(items().length === 3 && bell().textContent.includes('2'), 'All Notifications contains three authorized notices and a two-unread bell badge')
  assert(!items().some(node => /Critical Farm Alert|Farm Condition Warning|Farm Condition Normalized/.test(node.textContent)), 'Historical sensor alerts are absent from All Notifications')
  assert(items().some(node => node.textContent.includes('Farm Biosecurity Request')) && items().some(node => node.textContent.includes('Blood Test Request')), 'Both existing veterinary service notification subjects remain')
  assert(items().some(node => node.textContent.includes('Critical ammonia')), 'A service message mentioning environmental conditions is retained')
  passed.push('All Notifications and bell badge match the real backend-filtered payload; veterinary services remain visible')
  tab('Unread (2)').click(); await wait(() => items().length === 2)
  assert(items().every(node => node.textContent.includes('New Service Request')), 'Unread tab contains only the two unread service notices')
  assert(!items().some(node => /Critical Farm Alert|Farm Condition Warning|Farm Condition Normalized/.test(node.textContent)), 'Unread tab has no historical sensor notices')
  tab('All Notifications').click(); await wait(() => items().length === 3)
  document.dispatchEvent(new Event('visibilitychange')); await sleep(80)
  assert(items().length === 3 && tab('Unread (2)'), 'Automatic visibility refresh keeps the filtered list and unread count')
  passed.push('Unread and All tabs, counts and automatic refresh consistently exclude environmental notifications')
  await render('admin')
  assert(items().some(node => node.textContent.includes('Critical Farm Alert')), 'Staff retains its existing environmental records')
  await render('super_admin')
  assert(items().some(node => node.textContent.includes('Critical Farm Alert')), 'Super Admin retains its existing environmental records')
  assert(calls.every(call => call.method === 'get') && !errors.length, JSON.stringify(errors))
  passed.push('Other role lists remain unchanged and browser review performs no data writes or runtime errors')
  window.vetNotificationResults = { passed }
} catch (error) { window.vetNotificationResults = { passed, error: error.stack, errors }; console.error(error) }
