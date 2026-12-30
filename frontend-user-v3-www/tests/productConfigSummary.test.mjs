import assert from 'node:assert/strict'

import { ref } from 'vue'

import {
  DATA_DISK_KEY,
  shouldShowNumberConfigInSummary,
  useWebsiteProductConfigurator,
} from '../src/views/website/products/useWebsiteProductConfigurator.js'

// 数据盘 key 口径：data_disk_size 与带序号后缀的数据盘
assert.equal(DATA_DISK_KEY.test('data_disk_size'), true)
assert.equal(DATA_DISK_KEY.test('data_disk_size_2'), true)
assert.equal(DATA_DISK_KEY.test('data_disk_size_12'), true)
assert.equal(DATA_DISK_KEY.test('system_disk_size'), false)
assert.equal(DATA_DISK_KEY.test('data_disk'), false)
assert.equal(DATA_DISK_KEY.test('data_disk_size_tmp'), false)

// 数据盘 <=0 不进摘要；正值正常展示
assert.equal(shouldShowNumberConfigInSummary({ key: 'data_disk_size' }, 0), false)
assert.equal(shouldShowNumberConfigInSummary({ key: 'data_disk_size' }, '0'), false)
assert.equal(shouldShowNumberConfigInSummary({ key: 'data_disk_size_2' }, -10), false)
assert.equal(shouldShowNumberConfigInSummary({ key: 'data_disk_size_2' }, ''), false)
assert.equal(shouldShowNumberConfigInSummary({ key: 'data_disk_size' }, 20), true)
assert.equal(shouldShowNumberConfigInSummary({ key: 'data_disk_size_12' }, '20'), true)

// 普通配置保持原有规则：0 值仍展示，未定义/空值不展示
assert.equal(shouldShowNumberConfigInSummary({ key: 'system_disk_size' }, 0), true)
assert.equal(shouldShowNumberConfigInSummary({ key: 'custom_quota' }, 0), true)
assert.equal(shouldShowNumberConfigInSummary({ key: 'custom_quota' }, ''), true)
assert.equal(shouldShowNumberConfigInSummary({ key: 'custom_quota' }, undefined), false)
assert.equal(shouldShowNumberConfigInSummary({ key: 'custom_quota' }, null), false)

function numberConfig(overrides) {
  return {
    id: 0,
    spec_key: '',
    form_key: '',
    hidden: 0,
    required: 0,
    sort_order: 0,
    option_type: 9,
    option_mode: 'range',
    parameter: '',
    qty_minimum: 0,
    qty_maximum: 2000,
    qty_step: 1,
    qty_stage: 1,
    unit: 'G',
    suffix_text: '',
    text_content: '',
    description: '',
    sub: [],
    ...overrides,
  }
}

const productDetail = ref({
  id: 2001,
  name: '测试机型',
  pricing_entries: [],
  config_options: [
    numberConfig({
      id: 1,
      field: 'system_disk_size',
      form_key: 'system_disk_size',
      name: '系统盘',
      sort_order: 1,
    }),
    numberConfig({
      id: 2,
      field: 'data_disk_size',
      form_key: 'data_disk_size',
      name: '数据盘',
      sort_order: 2,
    }),
    numberConfig({
      id: 3,
      field: 'data_disk_size_2',
      form_key: 'data_disk_size_2',
      name: '数据盘 2',
      sort_order: 3,
      unit: 'GB',
    }),
    numberConfig({
      id: 4,
      field: 'custom_quota',
      form_key: 'custom_quota',
      name: '自定义配额',
      sort_order: 4,
      unit: 'GB',
    }),
  ],
})

const configurator = useWebsiteProductConfigurator(productDetail)
const { configForm, summaryItems, buildConfigPayload } = configurator

// 默认 0G 数据盘不进入摘要，普通配置的 0 值照常展示
configForm.system_disk_size_num = 40
configForm.data_disk_size_num = 0
configForm.data_disk_size_2_num = 0
configForm.custom_quota_num = 0

let items = summaryItems.value
assert.deepEqual(
  items.map((item) => [item.key, item.value]),
  [
    ['system_disk_size', '40G'],
    ['custom_quota', '0GB'],
  ],
)
assert.equal(
  items.some((item) => DATA_DISK_KEY.test(item.key)),
  false,
)

// 正值数据盘（含带序号后缀）正常进入摘要，0G 的第二块盘仍不展示
configForm.data_disk_size_num = 20
configForm.data_disk_size_2_num = 0
items = summaryItems.value
assert.deepEqual(
  items.map((item) => [item.key, item.value]),
  [
    ['system_disk_size', '40G'],
    ['data_disk_size', '20G'],
    ['custom_quota', '0GB'],
  ],
)

configForm.data_disk_size_num = '0'
configForm.data_disk_size_2_num = 30
items = summaryItems.value
assert.deepEqual(
  items.map((item) => [item.key, item.value]),
  [
    ['system_disk_size', '40G'],
    ['data_disk_size_2', '30GB'],
    ['custom_quota', '0GB'],
  ],
)

// 负数数据盘同样视为未启用
configForm.data_disk_size_num = -10
configForm.data_disk_size_2_num = 0
assert.equal(
  summaryItems.value.some((item) => DATA_DISK_KEY.test(item.key)),
  false,
)

// 与报价 payload 口径一致：数据盘只提交正值，普通配置的零值本来就不提交
configForm.data_disk_size_num = 0
configForm.data_disk_size_2_num = 0
let payload = buildConfigPayload()
assert.equal('data_disk_size' in payload, false)
assert.equal('data_disk_size_2' in payload, false)
assert.equal(payload.system_disk_size, 40)
assert.equal('custom_quota' in payload, false)

configForm.data_disk_size_num = 20
configForm.data_disk_size_2_num = 0
payload = buildConfigPayload()
assert.equal(payload.data_disk_size, 20)
assert.equal('data_disk_size_2' in payload, false)

console.log('productConfigSummary tests passed')
