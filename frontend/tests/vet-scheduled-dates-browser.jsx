import { createRoot } from 'react-dom/client'
import { MemoryRouter } from 'react-router-dom'
import VaccinationRequests from '../src/pages/vet/VaccinationRequests'
import VetDashboard from '../src/pages/vet/Dashboard'
import api from '../src/api/axios'
import { setAuth } from '../src/utils/auth'
import { SAN_JOSE_CENTER } from '../src/constants/sanJoseBoundary'
import '../src/index.css'

// All records and requests are isolated fixtures; no backend/database is used.
const root = createRoot(document.querySelector('#root'))
const passed = [], errors = [], calls = []
window.addEventListener('error', event => errors.push(event.message))
window.addEventListener('unhandledrejection', event => errors.push(String(event.reason)))
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms))
const assert = (condition, message) => { if (!condition) throw Error(message) }
const wait = async predicate => { for (let i = 0; i < 250; i++) { if (predicate()) return; await sleep(20) } throw Error('Scheduled date fixture timed out') }
const farms = ['Combined Services Farm', 'Rescheduled Blood Test Farm', 'December Seven Farm', 'Biosecurity Farm'].map((farm_name, index) => ({
  id: index + 1, farm_name, latitude: SAN_JOSE_CENTER[0] + [.007, -.006, .008, -.008][index], longitude: SAN_JOSE_CENTER[1] + [-.01, -.01, .01, .01][index],
}))
const record = (id, farm, type, scheduled_at) => ({ id, request_number: `SR-${1000 + id}`, farm_id: farm, farm_name: farms[farm - 1].farm_name, owner_name: 'Local Fixture Owner', barangay: 'Local review fixture', farm_size: 'Small', service_type: `${type} Request`, status: 'Scheduled', accepted_by_id: 900, accepted_by: 'Local Veterinarian', created_at: '2026-11-13T02:00:00Z', scheduled_at })
const initial = [record(1, 1, 'Farm Biosecurity', '2026-12-01T16:30:00Z'), record(2, 1, 'Blood Test', '2026-12-08T02:00:00Z'), { ...record(3, 2, 'Blood Test', '2026-12-03T02:00:00Z'), previous_scheduled_at: '2026-12-01T02:00:00Z' }, record(4, 3, 'Blood Test', '2026-12-07T02:00:00Z'), record(5, 4, 'Farm Biosecurity', '2026-12-08T02:00:00Z')]
let records = structuredClone(initial), key = 0
api.defaults.adapter = async config => {
  calls.push({ method: config.method, url: config.url })
  assert(config.method === 'get', 'No scheduling or other application writes are permitted in this display fixture')
  const response = data => ({ data: { data }, status: 200, statusText: 'OK', headers: {}, config })
  if (config.url === '/notifications') return { ...response([]), data: { data: [], unread_count: 0, total_count: 0 } }
  if (config.url === '/vet/dashboard') return response({ vet_name: 'Local Review', total_farms: farms.length })
  if (config.url === '/vet/farms') return response(farms)
  if (config.url === '/vet/vaccination-requests') {
    if (!config.params?.per_page) return response({ scheduled: structuredClone(records) })
    const tab = config.params.tab
    const items = tab === 'scheduled' ? structuredClone(records) : [{ ...record(9 + ['pending', 'overdue', 'completed', 'history'].indexOf(tab), 4, 'Farm Biosecurity', '2026-10-01T02:00:00Z'), status: tab === 'pending' ? 'Pending' : tab === 'completed' ? 'Completed' : tab === 'history' ? 'Cancelled' : 'Scheduled' }]
    return response({ query_key: config.params.query_key, items, total: items.length, page: 1, current_page: 1, last_page: 1, per_page: 10 })
  }
  throw Error(`Unexpected fixture request: ${config.url}`)
}
const button = text => [...document.querySelectorAll('button')].find(node => node.textContent === text)
const tableTab = text => [...document.querySelectorAll('.agb-ui-tab')].find(node => node.textContent === text)
const dateHeader = () => document.querySelector('thead tr')?.children[4].textContent
const rows = () => [...document.querySelectorAll('tbody tr')]
const rowDate = number => rows().find(row => row.children[0].textContent === number)?.children[4].textContent
const panelRows = () => [...document.querySelectorAll('section div')].filter(node => node.style.cursor === 'pointer')
const panelPairs = () => panelRows().map(node => ({ name: node.firstElementChild.firstElementChild.textContent, date: node.firstElementChild.lastElementChild.textContent }))
const pins = () => [...document.querySelectorAll('.leaflet-marker-pane > .leaflet-marker-icon')]
async function render(view) {
  root.render(null); await wait(() => !document.querySelector('#root').childElementCount)
  setAuth('synthetic-date-display-token', { id: 900, role: 'vet', name: 'Local Veterinarian' })
  root.render(<MemoryRouter key={++key} initialEntries={[view === 'table' ? '/vet/vaccination-requests' : '/vet/dashboard']}>{view === 'table' ? <VaccinationRequests /> : <VetDashboard />}</MemoryRouter>)
  if (view === 'table') { await wait(() => rows().length === 1); tableTab('Scheduled').click(); await wait(() => rows().length === records.length) }
  else await wait(() => pins().length === farms.length && panelRows().length === 3)
}
window.vetDatesPreview = async view => {
  records = structuredClone(initial)
  await render(view === 'table' ? 'table' : 'dashboard')
  if (view === 'biosecurity') { button('Farm Biosecurity').click(); await wait(() => panelRows().length === 2) }
  await sleep(200)
}
try {
  await render('table')
  assert(dateHeader() === 'Scheduled Date', 'Only the Scheduled tab is labelled Scheduled Date')
  assert(rowDate('SR-1001') === 'December 2, 2026', 'UTC evening scheduled date displays the next Manila date')
  assert(rowDate('SR-1003') === 'December 3, 2026', 'Rescheduled record uses current scheduled_at, not created_at or previous_scheduled_at')
  assert(!rows().some(row => row.children[4].textContent === 'November 13, 2026'), 'Scheduled dates do not use request submission date')
  records.push(record(6, 4, 'Blood Test', null))
  document.dispatchEvent(new Event('visibilitychange')); await wait(() => rowDate('SR-1006') === '—')
  assert(rowDate('SR-1006') !== 'November 13, 2026', 'Missing scheduled date does not fall back to the submission date')
  records = structuredClone(initial)
  passed.push('Scheduled table shows current service dates with full month names and Manila timezone')
  for (const [index, name] of ['Pending', 'Overdue', 'Completed', 'History'].entries()) {
    tableTab(name).click(); await wait(() => rows().length === 1 && rowDate(`SR-${1009 + index}`) === 'November 13, 2026')
    assert(dateHeader() === 'Date', `${name} preserves the existing Date heading and submission date`)
  }
  passed.push('Pending, Overdue, Completed and History retain their existing date field and heading')
  records = records.map(row => row.id === 3 ? { ...row, scheduled_at: '2026-12-10T02:00:00Z', previous_scheduled_at: row.scheduled_at } : row)
  tableTab('Scheduled').click(); await wait(() => rowDate('SR-1003') === 'December 10, 2026')
  assert(records.find(row => row.id === 3).created_at === '2026-11-13T02:00:00Z', 'Original request date remains unchanged in fixture')
  records = structuredClone(initial)
  await render('dashboard')
  const bloodDates = panelPairs().map(row => row.date)
  assert(JSON.stringify(bloodDates) === JSON.stringify(['December 3, 2026', 'December 7, 2026', 'December 8, 2026']), 'Blood Test dates are full month names and remain chronologically sorted')
  assert(panelPairs()[0].name === 'Rescheduled Blood Test Farm', 'Dashboard uses the same updated schedule as the table')
  const pinColors = pins().map(node => node.firstElementChild.style.background)
  assert(pinColors[0].includes('linear-gradient') && pinColors[1] === 'rgb(15, 118, 110)' && pinColors[3] === 'rgb(67, 56, 202)', 'Combined, teal and purple marker colors remain')
  const panel = document.querySelector('section')
  assert(panel.textContent.includes('Blood Test Requests3'), 'Blood Test count is unchanged')
  button('Farm Biosecurity').click(); await wait(() => panelRows().length === 2)
  assert(JSON.stringify(panelPairs().map(row => row.date)) === JSON.stringify(['December 2, 2026', 'December 8, 2026']), 'Biosecurity uses the same format and Manila calendar dates')
  assert(JSON.stringify(pins().map(node => node.firstElementChild.style.background)) === JSON.stringify(pinColors), 'Tab switching does not change marker status')
  passed.push('Both dashboard tabs use scheduled long dates, unchanged chronological order, counts and marker colors')
  panelRows()[0].click(); await wait(() => document.querySelector('.leaflet-popup-content')?.textContent.includes('Combined Services Farm'))
  records = records.map(row => row.id === 1 ? { ...row, scheduled_at: '2026-12-09T02:00:00Z', previous_scheduled_at: row.scheduled_at } : row)
  document.dispatchEvent(new Event('visibilitychange'))
  await wait(() => panelPairs()[0]?.date === 'December 8, 2026' && panelPairs()[1]?.date === 'December 9, 2026')
  assert(document.querySelector('.leaflet-popup-content')?.textContent.includes('Combined Services Farm'), 'Panel click and refreshed marker popup remain functional')
  assert(!errors.length && calls.every(call => call.method === 'get'), JSON.stringify(errors))
  passed.push('Updated schedules refresh and reorder from scheduled_at without writes; map focus and popup remain functional')
  window.vetScheduledDatesResults = { passed }
} catch (error) { window.vetScheduledDatesResults = { passed, error: error.stack, errors }; console.error(error) }
