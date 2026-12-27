import assert from 'node:assert/strict'
import { test } from 'node:test'

import { generateInstancePassword } from '../runtime/instancePassword.ts'

const ALLOWED =
  'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#*_-+='
const CATEGORY_PATTERNS = [/[a-z]/, /[A-Z]/, /[2-9]/, /[!@#*_\-+=]/]

test('instance password meets upstream panels category and character rules', () => {
  for (let sample = 0; sample < 300; sample += 1) {
    const password = generateInstancePassword()
    assert.equal(password.length, 16)
    assert.equal(new Set(password).size, 16)
    for (const char of password) {
      assert.ok(ALLOWED.includes(char), `unexpected char: ${char}`)
    }
    for (const pattern of CATEGORY_PATTERNS) {
      assert.match(password, pattern)
    }
    assert.doesNotMatch(password, /[lIO01\/$%^&()]/)
  }
})

test('instance password output is not fixed and has no category-order prefix', () => {
  const samples = new Set(
    Array.from({ length: 30 }, () => generateInstancePassword()),
  )
  assert.ok(samples.size > 1)
  for (const password of samples) {
    assert.doesNotMatch(password, /^[a-z][A-Z][2-9][!@#*_\-+=]/)
  }
})
