// 魔方云与魔方财务等上游实例面板共同接受的随机密码字符集：
// 不含易混淆的 l/I/O/0/1 以及部分面板会拒绝的 / $ % ^ & ( ) 等符号。
const PASSWORD_POOLS = [
  'abcdefghijkmnopqrstuvwxyz',
  'ABCDEFGHJKLMNPQRSTUVWXYZ',
  '23456789',
  '!@#*_-+=',
] as const

const PASSWORD_LENGTH = 16
const BYTE_RANGE = 256

function randomIndex(size: number): number {
  if (!Number.isInteger(size) || size <= 0 || size > BYTE_RANGE) {
    throw new RangeError('invalid password random range')
  }
  const crypto = globalThis.crypto
  if (!crypto || typeof crypto.getRandomValues !== 'function') {
    throw new Error('secure random source is unavailable')
  }

  // 丢弃不能整除的尾部字节，避免 `random % size` 的取模偏差。
  const limit = BYTE_RANGE - (BYTE_RANGE % size)
  const byte = new Uint8Array(1)
  do {
    crypto.getRandomValues(byte)
  } while (byte[0] >= limit)
  return byte[0] % size
}

/**
 * 生成供客户实例面板接受的强随机密码：16 位、四类字符必含、字符不重复。
 * 绝不回退到 Math.random；没有密码学随机源时直接报错。
 */
export function generateInstancePassword(): string {
  const all = PASSWORD_POOLS.join('')
  const chars: string[] = []
  const used = new Set<string>()

  for (const pool of PASSWORD_POOLS) {
    const char = pool[randomIndex(pool.length)]
    chars.push(char)
    used.add(char)
  }

  const remaining = [...all].filter((char) => !used.has(char))
  while (chars.length < PASSWORD_LENGTH) {
    chars.push(remaining.splice(randomIndex(remaining.length), 1)[0])
  }

  // 打散类别固定顺序，避免结果总以「小写、大写、数字、符号」开头。
  for (let index = chars.length - 1; index > 0; index -= 1) {
    const swapIndex = randomIndex(index + 1)
    ;[chars[index], chars[swapIndex]] = [chars[swapIndex], chars[index]]
  }

  return chars.join('')
}
