import test from 'node:test'
import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'

const source = await readFile(new URL('../../resources/js/views/messages/Messages.vue', import.meta.url), 'utf8')
const functions = source.slice(source.indexOf('const PRODUCT_SUGGESTION_MAX_AGE_MS'), source.indexOf('const getCachedSessionMessages'))
const setup = (cache = new Map()) => new Function('ref', 'readCachedJson', 'writeCachedJson', 'resolveProductImageUrl', `
  ${functions}
  return { normalizeProductSuggestions, handleProductImageError }
`)(
  value => ({ value }),
  (key, fallback) => cache.has(key) ? JSON.parse(cache.get(key)) : fallback,
  (key, value) => cache.set(key, JSON.stringify(value)),
  value => value.startsWith('/api/') ? `https://armely.com/store${value}` : value,
)

test('failed images stay suppressed when server responses or browser cache recreate the product', () => {
  const cache = new Map()
  const first = setup(cache)
  const product = { product_id: '1', name: 'Tablet', image_url: '/api/v1/img-proxy?url=expired' }
  const [card] = first.normalizeProductSuggestions([product])
  first.handleProductImageError(card)
  assert.equal(card._imgError, true)
  assert.equal(first.normalizeProductSuggestions([product])[0]._imgError, true)
  assert.equal(setup(cache).normalizeProductSuggestions([product])[0]._imgError, true)
  assert.equal(first.normalizeProductSuggestions([{ ...product, image_url: 'https://cdn.example/new.jpg' }])[0]._imgError, false)
})

test('missing images and malformed cached failure maps do not break product cards', () => {
  for (const invalid of [null, [], 'invalid']) {
    const cache = new Map([['mela-chat:failed-product-images', JSON.stringify(invalid)]])
    const images = setup(cache)
    const [card] = images.normalizeProductSuggestions([{ product_id: '1', image_url: null }])
    assert.equal(card.image_url, '')
    images.handleProductImageError(card)
    assert.equal(card.product_id, '1')
  }
})
