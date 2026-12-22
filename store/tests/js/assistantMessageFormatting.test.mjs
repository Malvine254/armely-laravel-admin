import test from 'node:test'
import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'

const source = await readFile(new URL('../../resources/js/views/messages/Messages.vue', import.meta.url), 'utf8')
const start = source.indexOf('const formatSessionPreview =')
const end = source.indexOf('const updateSessionPreviewInstantly =', start)
const formatSessionPreview = new Function(`${source.slice(start, end)}; return formatSessionPreview`)()

test('conversation previews display Markdown labels rather than raw formatting', () => {
  assert.equal(formatSessionPreview('You are right: I searched **"ipad"** again.'), 'You are right: I searched "ipad" again.')
  assert.equal(formatSessionPreview('## Matches\n- __Tablet__ with `USB-C`\n- [View details](/products/123)'), 'Matches Tablet with USB-C View details')
})

test('truncated previews remove unfinished emphasis without changing model identifiers', () => {
  assert.equal(formatSessionPreview('Compare **iPad Air MODEL_A_B'), 'Compare iPad Air MODEL_A_B')
  assert.equal(formatSessionPreview('SKU: ABC_123#US | 2 * 3 = 6'), 'SKU: ABC_123#US | 2 * 3 = 6')
  assert.equal(formatSessionPreview(null), '')
})
