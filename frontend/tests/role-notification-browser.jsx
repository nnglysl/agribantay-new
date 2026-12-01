import { createRoot } from 'react-dom/client'
import { MemoryRouter } from 'react-router-dom'
import AdminLayout from '../src/components/AdminLayout'
import FarmerLayout from '../src/components/FarmerLayout'
import VetLayout from '../src/components/VetLayout'
import FarmProvider from '../src/context/FarmProvider'
import api from '../src/api/axios'
import { setAuth } from '../src/utils/auth'
import '../src/index.css'

// Full notification payloads are exported by the real NotificationController
// from isolated SQLite tests. Browser read actions update cloned fixture data
// only: no production API, application database or external provider is used.
const original = await (await fetch('/__role-notification-fixture')).json()
let payloads = structuredClone(original)
const root = createRoot(document.querySelector('#root'))
const passed = [], calls = [], errors = []
window.addEventListener('error', event => errors.push(event.message))
window.addEventListener('unhandledrejection', event => errors.push(String(event.reason)))
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms))
const assert = (condition, message) => { if (!condition) throw Error(message) }
const wait = async predicate => { for (let i = 0; i < 250; i++) { if (predicate()) return; await sleep(20) } throw Error('Role notification fixture timed out') }
let role = 'super_admin', renderKey = 0
const recompute = () => {
  payloads[role].total_count = payloads[role].data.length
  payloads[role].unread_count = payloads[role].data.filter(row => !row.is_read).length
}
api.defaults.adapter = async config => {
  calls.push({ role, method: config.method, url: config.url })
  const response = data => ({ data, status: 200, statusText: 'OK', headers: {}, config })
  if (config.method === 'get' && config.url === '/notifications') {
    const payload = structuredClone(payloads[role])
    payload.data = payload.data.slice(0, config.params?.limit || 10)
    payload.has_more = payload.total_count > payload.data.length
    return response(payload)
  }
  if (config.method === 'patch' && config.url === '/notifications/read-all') {
    payloads[role].data.forEach(row => { row.is_read = true })
    recompute(); return response({ success: true })
  }
  const read = config.url.match(/^\/notifications\/(\d+)\/read$/)
  if (config.method === 'patch' && read) {
    const row = payloads[role].data.find(row => row.id === Number(read[1]))
    assert(row, 'Mark-read is restricted to this role fixture user')
    row.is_read = true; recompute(); return response({ success: true })
  }
  if (config.method === 'get' && config.url === '/farmer/farms') return response({ data: [{ id: 1, farm_name: 'Calansayan Poultry Farm', current_status: 'Safe', barangay: 'Calansayan' }] })
  throw Error(`Unexpected role fixture API: ${config.method} ${config.url}`)
}
const bell = () => document.querySelector('button[aria-label="Notifications"]')
const notificationList = () => document.querySelector('[aria-label="Notification items"]')
const panel = () => notificationList()?.parentElement
const cards = () => [...document.querySelectorAll('[aria-label="Notification items"] .agb-dropdown-option')]
const tab = text => [...(panel()?.querySelectorAll('.agb-ui-tab') || [])].find(node => node.textContent === text)
const unreadTab = () => [...(panel()?.querySelectorAll('.agb-ui-tab') || [])].find(node => node.textContent.startsWith('Unread ('))
const unread = () => Number(unreadTab()?.textContent.match(/\((\d+)\)/)?.[1])
const markAll = () => [...(panel()?.querySelectorAll('span') || [])].find(node => node.textContent === 'Mark all as read')
const rolePath = { super_admin: '/superadmin/dashboard', admin: '/admin/dashboard', farm_owner: '/farmowner/dashboard', vet: '/vet/dashboard' }
const content = <><h1 style={{ margin: 0, fontSize: 24, color: '#16311d' }}>Dashboard</h1><p style={{ marginTop: 6, color: '#6b7770', fontSize: 13 }}>Welcome back, Local Review</p></>
async function render(nextRole = 'super_admin', reset = true) {
  root.render(null); await wait(() => !document.querySelector('#root').childElementCount)
  role = nextRole
  if (reset) payloads[role] = structuredClone(original[role])
  setAuth('synthetic-role-notification-token', { id: payloads[role].data[0].user_id, role, first_name: 'Local', last_name: 'Review' })
  const layout = role === 'farm_owner' ? <FarmProvider><FarmerLayout>{content}</FarmerLayout></FarmProvider>
    : role === 'vet' ? <VetLayout>{content}</VetLayout> : <AdminLayout>{content}</AdminLayout>
  root.render(<MemoryRouter key={++renderKey} initialEntries={[rolePath[role]]}>{layout}</MemoryRouter>)
  await wait(bell); bell().click()
  await wait(() => cards().length === payloads[role].data.length && unreadTab())
}
window.roleNotificationPreview = async (nextRole, view = 'all') => {
  await render(nextRole)
  if (view === 'unread') { unreadTab().click(); await wait(() => cards().length === payloads[role].unread_count) }
  await sleep(150)
}
try {
  for (const nextRole of ['super_admin', 'admin', 'farm_owner', 'vet']) {
    await render(nextRole)
    const expected = original[nextRole]
    assert(JSON.stringify([...panel().querySelectorAll('.agb-ui-tab')].map(node => node.textContent)) === JSON.stringify(['All Notifications', `Unread (${expected.unread_count})`]), `${role}: only existing All Notifications and Unread tabs`)
    assert(cards().length === expected.data.length && unread() === expected.unread_count, `${role}: filtered list and unread count match the actual controller response`)
    assert(bell().textContent.endsWith(String(expected.unread_count)), `${role}: badge matches filtered unread count`)
    for (const row of expected.data) assert(cards().some(node => node.textContent.includes(row.title) && node.textContent.includes(row.message)), `${role}: visible API row ${row.id} is displayed without rewriting content`)
    if (role === 'super_admin') assert(expected.data.every(row => ['Sensor Alert', 'maintenance_overdue'].includes(row.type)), 'Super Admin receives monitoring/compliance rows only')
    if (role === 'admin') assert(!expected.data.some(row => row.type === 'Request Update' || row.message.startsWith('You scheduled an inspection')), 'Staff has no veterinary requests or reliably identified scheduling self-notices')
    if (role === 'vet') assert(!expected.data.some(row => row.type === 'Sensor Alert') && expected.data.some(row => row.type === 'Request Update'), 'Existing veterinarian sensor exclusion and service notices remain')
    unreadTab().click(); await wait(() => cards().length === expected.unread_count)
    assert(cards().every(node => expected.data.some(row => !row.is_read && node.textContent.includes(row.message))), `${role}: Unread excludes read notices`)
    tab('All Notifications').click(); await wait(() => cards().length === expected.data.length)
  }
  passed.push('All four roles use All Notifications/Unread with filtered controller rows, correct badges, and unchanged veterinarian visibility')

  await render('super_admin')
  const previousCount = payloads[role].data.length
  const previousUnread = payloads[role].unread_count
  payloads[role].data.unshift({ ...payloads[role].data.find(row => row.type === 'Sensor Alert'), id: 990001, title: 'Critical Condition Detected', message: 'Critical condition detected at "Aya Poultry Farm". Please review and schedule an inspection.', is_read: false })
  recompute()
  document.dispatchEvent(new Event('visibilitychange'))
  await wait(() => cards().length === previousCount + 1 && unread() === previousUnread + 1)
  assert(bell().textContent.endsWith(String(previousUnread + 1)), 'Automatic refresh updates badge without reopening the panel')
  passed.push('Existing automatic visibility refresh updates notification rows and filtered unread count')

  for (const nextRole of ['super_admin', 'admin', 'farm_owner', 'vet']) {
    await render(nextRole)
    const firstUnreadIndex = payloads[role].data.findIndex(row => !row.is_read)
    const firstUnread = payloads[role].data[firstUnreadIndex]
    const beforeUnread = payloads[role].unread_count
    const firstCard = cards()[firstUnreadIndex]
    firstCard.click(); await wait(() => !notificationList())
    bell().click(); await wait(() => unread() === beforeUnread - 1 && cards().length === payloads[role].data.length)
    assert(calls.some(call => call.role === role && call.method === 'patch' && call.url === `/notifications/${firstUnread.id}/read`), `${role}: existing single-read action uses the selected notice`)
    markAll().click(); await wait(() => unread() === 0)
    assert(payloads[role].data.every(row => row.is_read), `${role}: mark-all updates visible fixture records`)
    unreadTab().click(); await wait(() => cards().length === 0)
    assert(notificationList().textContent.includes('No unread notifications'), `${role}: existing empty unread state remains`)
    tab('All Notifications').click(); await wait(() => cards().length === original[role].data.length)
    assert(calls.some(call => call.role === role && call.method === 'patch' && call.url === '/notifications/read-all'), `${role}: existing mark-all route remains`)
  }
  passed.push('Single-read and mark-all actions, unread badge clearing, All/Unread switching, and empty states work for each role')
  assert(!errors.length, JSON.stringify(errors))
  assert(calls.every(call => call.method === 'get' || (call.method === 'patch' && /^\/notifications\/(?:read-all|\d+\/read)$/.test(call.url))), 'Only mocked notification read actions may mutate fixture state')
  window.roleNotificationResults = { passed }
} catch (error) { window.roleNotificationResults = { passed, error: error.stack, errors, calls }; console.error(error) }
