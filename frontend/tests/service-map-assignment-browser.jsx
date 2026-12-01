import { createRoot } from 'react-dom/client'
import { MemoryRouter } from 'react-router-dom'
import VetDashboard from '../src/pages/vet/Dashboard'
import Devices from '../src/pages/admin/Devices'
import DeviceAssignmentDialog from '../src/components/DeviceAssignmentDialog'
import api from '../src/api/axios'
import { setAuth } from '../src/utils/auth'
import { SAN_JOSE_CENTER } from '../src/constants/sanJoseBoundary'
import '../src/index.css'

// Isolated API fixtures: no application backend or database is contacted.
const root = createRoot(document.querySelector('#root'))
const passed = [], calls = [], errors = []
window.addEventListener('error', event => errors.push(event.message))
window.addEventListener('unhandledrejection', event => errors.push(String(event.reason)))
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms))
const assert = (condition, message) => { if (!condition) throw Error(message) }
const wait = async predicate => { for (let i = 0; i < 250; i++) { if (predicate()) return; await sleep(20) } throw Error('Focused fixture timed out') }
const farms = ['Combined Services Farm', 'Biosecurity Farm', 'Blood Test Farm', 'No Scheduled Service Farm', 'No Coordinates Farm'].map((farm_name, index) => ({
  id: index + 1, farm_name, barangay: 'Local review fixture',
  latitude: index === 4 ? null : SAN_JOSE_CENTER[0] + [.007, -.006, .008, -.008][index],
  longitude: index === 4 ? null : SAN_JOSE_CENTER[1] + [-.01, -.01, .01, .01][index],
}))
const request = (id, farm, service_type, status = 'Scheduled') => ({ id, farm_id: String(farm), farm_name: farms[farm - 1].farm_name, service_type: `${service_type} Request`, status, scheduled_at: '2026-11-28T02:00:00Z' })
const initial = [request(1, 1, 'Farm Biosecurity'), request(2, 1, 'Blood Test'), request(3, 2, 'Farm Biosecurity'), request(4, 3, 'Blood Test'), request(5, 4, 'Blood Test', 'Pending'), request(6, 4, 'Farm Biosecurity', 'Completed')]
let records = structuredClone(initial), key = 0, farmMode = 'ready', releaseFarms, rejectFarms
const device = { id: 7, device_name: 'AGB-D01', farm_id: 4, farm_name: farms[3].farm_name, house_name: 'House 2', status: 'Active', connectivity: 'Offline', assignment_version: 10 }
api.defaults.adapter = async config => {
  calls.push({ method: config.method, url: config.url })
  assert(config.method === 'get', 'Focused review must not write application data')
  const response = data => ({ data: { data }, status: 200, statusText: 'OK', headers: {}, config })
  if (config.url === '/vet/dashboard') return response({ vet_name: 'Local Review', total_farms: farms.length })
  if (config.url === '/vet/farms') return response(structuredClone(farms))
  if (config.url === '/vet/vaccination-requests') return response({ scheduled: structuredClone(records.filter(r => ['Pending', 'Scheduled'].includes(r.status))) })
  if (config.url === '/admin/sensors') return response([device])
  if (config.url === '/notifications') return { ...response([]), data: { data: [], unread_count: 0, total_count: 0 } }
  if (config.url === '/admin/farms') {
    if (farmMode === 'delay') return new Promise((resolve, reject) => { releaseFarms = () => resolve(response(structuredClone(farms))); rejectFarms = () => reject(Error('Synthetic farm retrieval failure')) })
    return response(structuredClone(farms))
  }
  if (config.url === '/farms/1/poultry-houses') return response({ farm_id: 1, available: true, inventory_status: 'verified', can_manage: true, houses: [{ id: 11, name: 'House 1', status: 'Active', assigned_devices: [] }] })
  throw Error(`Unexpected fixture request: ${config.url}`)
}
const button = text => [...document.querySelectorAll('button')].find(node => node.textContent === text)
const pins = () => [...document.querySelectorAll('.leaflet-marker-pane > .leaflet-marker-icon')]
const color = index => pins()[index]?.firstElementChild.style.background
const colors = () => pins().map((_, i) => color(i))
const input = () => document.querySelector('#device-assignment-farm')
const list = () => document.querySelector('#device-assignment-farm-list')
const type = value => {
  Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input(), value)
  input().dispatchEvent(new Event('input', { bubbles: true }))
}
const renderVet = async () => {
  root.render(null); await wait(() => !document.querySelector('#root').childElementCount)
  records = structuredClone(initial)
  setAuth('local-fixture-only', { id: 900, name: 'Local Review', role: 'vet' })
  root.render(<MemoryRouter key={++key} initialEntries={['/vet/dashboard']}><VetDashboard /></MemoryRouter>)
  await wait(() => pins().length === 4)
}
const renderDevices = async () => {
  root.render(null); await wait(() => !document.querySelector('#root').childElementCount)
  setAuth('local-fixture-only', { id: 901, name: 'Local Review', role: 'super_admin' })
  root.render(<MemoryRouter key={++key} initialEntries={['/superadmin/devices']}><Devices /></MemoryRouter>)
  await wait(() => button('Change Assignment'))
}
const openAssignment = async () => {
  farmMode = 'delay'; releaseFarms = null; rejectFarms = null
  button('Change Assignment').click()
  await wait(() => input() && releaseFarms)
  input().focus()
  input().dispatchEvent(new FocusEvent('focusin', { bubbles: true }))
  await wait(() => input() && releaseFarms && list()?.textContent.includes('Loading farms...'))
}
window.focusedPreview = async variant => {
  if (variant === 'vet') {
    await renderVet()
    pins()[0].click()
    await wait(() => document.querySelector('.leaflet-popup-content'))
    await sleep(250)
    return
  }
  await renderDevices(); await openAssignment()
  if (variant === 'loaded') { releaseFarms(); await wait(() => list()?.querySelectorAll('[role=option]').length === 5) }
  if (variant === 'error') { rejectFarms(); await wait(() => list()?.querySelector('[role=alert]')) }
}
try {
  await renderVet()
  const expected = colors()
  assert(expected[0].includes('linear-gradient') && expected[0].includes('50%'), 'Both types share one equal split marker')
  assert(expected[1] === 'rgb(67, 56, 202)' && expected[2] === 'rgb(15, 118, 110)' && expected[3] === 'rgb(212, 216, 207)', 'Existing purple, teal and gray colors follow scheduled records, including mixed numeric/string farm IDs')
  assert(document.body.textContent.includes('Both scheduled request types'), 'Legend explains the split marker')
  passed.push('One pin per located farm; scheduled-only purple, teal, gray and equal split; existing colors and coordinates preserved')
  button('Farm Biosecurity').click(); await sleep(50)
  assert(JSON.stringify(colors()) === JSON.stringify(expected), 'Biosecurity tab retains full map status')
  const rows = () => [...document.querySelectorAll('span')].find(node => node.textContent === 'Farm Biosecurity Requests')?.parentElement.parentElement.nextElementSibling
  assert(rows()?.textContent.includes('Combined Services Farm') && rows().textContent.includes('Biosecurity Farm') && !rows().textContent.includes('Blood Test Farm'), 'Biosecurity panel filters correctly')
  button('Blood Test').click(); await sleep(50)
  assert(JSON.stringify(colors()) === JSON.stringify(expected) && document.body.textContent.includes('Blood Test Requests'), 'Blood Test tab preserves combined status')
  pins()[0].click(); await wait(() => document.querySelector('.leaflet-popup-content'))
  assert(document.querySelector('.leaflet-popup-content').textContent.includes('Farm Biosecurity Request') && document.querySelector('.leaflet-popup-content').textContent.includes('Blood Test Request'), 'Combined pin popup shows both schedules')
  passed.push('Both service tabs filter the panel without hiding combined map status; marker click shows both requests')
  records = records.filter(r => r.id !== 2)
  document.dispatchEvent(new Event('visibilitychange'))
  await wait(() => color(0) === expected[1])
  await sleep(300) // Leaflet fades the replaced popup out before removing its DOM.
  assert(document.querySelector('.leaflet-popup-content')?.textContent.includes('Farm Biosecurity Request') && !document.querySelector('.leaflet-popup-content')?.textContent.includes('Blood Test Request'), 'Refresh updates the open popup consistently')
  records = structuredClone(initial); document.dispatchEvent(new Event('visibilitychange'))
  await wait(() => color(0)?.includes('linear-gradient'))
  const combinedRow = [...document.querySelectorAll('div')].find(node => node.style.cursor === 'pointer' && node.textContent.includes('Combined Services Farm'))
  combinedRow.click(); await sleep(800)
  assert(document.querySelector('.leaflet-popup-content')?.textContent.includes('Combined Services Farm'), 'Panel focus action opens and retains the farm popup after selection rerender')
  passed.push('Automatic visibility refresh removes/restores split colors and updates popup; panel focus remains functional')
  await renderDevices()
  assert(!calls.some(call => call.url === '/admin/farms'), 'Devices retains lazy farm retrieval performance improvement')
  await openAssignment()
  assert(!input().disabled && !list().textContent.includes('No matching farms found'), 'Initial loading has no premature empty message and permits typing')
  type('Combined'); await sleep(30)
  assert(input().value === 'Combined' && list().textContent.includes('Loading farms...'), 'Search remains editable while retrieval is pending')
  releaseFarms(); await wait(() => list()?.querySelectorAll('[role=option]').length === 1)
  assert(list().textContent.includes('Combined Services Farm') && input().value === 'Combined', 'Loaded suggestions immediately respect the in-flight query')
  type('unmatched-query'); await wait(() => list()?.textContent.includes('No matching farms found'))
  type(''); await wait(() => list()?.querySelectorAll('[role=option]').length === 5)
  input().dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true })); await sleep(20)
  input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
  await wait(() => !document.querySelector('#device-assignment-house').disabled)
  const select = document.querySelector('#device-assignment-house')
  select.value = '11'; select.dispatchEvent(new Event('change', { bubbles: true })); await sleep(20)
  button('Review Assignment').click(); await wait(() => button('Confirm Assignment'))
  assert(document.body.textContent.includes('Combined Services Farm') && document.body.textContent.includes('House 1'), 'Existing house selection and review remain available without writing')
  passed.push('Lazy loading message, typing during load, immediate filtered suggestions, true no-results, keyboard selection, house choice and Review Assignment')
  button('Cancel').click(); await wait(() => !input()); await openAssignment()
  rejectFarms(); await wait(() => list()?.querySelector('[role=alert]'))
  assert(!list().textContent.includes('No matching farms found') && !list().textContent.includes('Loading farms...'), 'Failure replaces loading with an error instead of no-results')
  button('Cancel').click(); await wait(() => !input())
  const before = calls.filter(call => call.url === '/admin/farms').length
  root.render(<DeviceAssignmentDialog key={++key} device={device} farms={[]} onClose={() => {}} onSuccess={() => {}} />)
  await wait(input); input().focus(); input().dispatchEvent(new FocusEvent('focusin', { bubbles: true }))
  await wait(() => list()?.textContent.includes('No matching farms found'))
  assert(calls.filter(call => call.url === '/admin/farms').length === before, 'Already supplied empty options are loaded, not loading')
  assert(errors.length === 0, JSON.stringify(errors))
  passed.push('Retrieval failure reports an error; supplied farm options avoid refetch; no API writes or runtime errors')
  window.focusedResults = { passed }
} catch (error) { window.focusedResults = { passed, error: `${error.stack}\nDOM: ${document.body.textContent}\nCalls: ${JSON.stringify(calls)}`, errors }; console.error(error) }
