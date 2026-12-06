import test from 'node:test';
import assert from 'node:assert/strict';
import { Schema } from '@tiptap/pm/model';
import { EditorState } from '@tiptap/pm/state';
import { youtubeId, validImage, readResponse, findUpload } from '../../resources/js/blog/content.js';

test('YouTube links are normalized without accepting lookalike hosts or injected IDs', () => {
    const id = 'dQw4w9WgXcQ';
    for (const link of [`https://youtube.com/watch?v=${id}&t=10`, `https://www.youtube.com/embed/${id}`, `https://m.youtube.com/shorts/${id}`, `https://youtu.be/${id}?si=abc`]) assert.equal(youtubeId(link), id);
    for (const link of [`https://youtube.com.evil.test/watch?v=${id}`, `https://evil.test@youtube.com/watch?v=${id}`, `https://youtube.com:8080/watch?v=${id}`, `javascript:alert(1)`, `//youtube.com/watch?v=${id}`, `https://youtube.com/watch?v=bad`, `https://youtu.be/%22onload%3Dalert(1)`]) assert.equal(youtubeId(link), null);
});

test('image preflight accepts the exact limit and rejects unsupported, empty and oversized files', () => {
    for (const type of ['image/jpeg', 'image/png', 'image/webp']) assert.equal(validImage({ type, size: 5 * 1024 * 1024 }), true);
    for (const file of [{ type: 'image/png', size: 0 }, { type: 'image/svg+xml', size: 30 }, { type: 'image/gif', size: 100 }, { type: 'image/png', size: 5 * 1024 * 1024 + 1 }]) assert.equal(validImage(file), false);
});

test('response handling preserves validation detail and turns HTML/session failures into useful recovery text', async () => {
    assert.deepEqual(await readResponse(new Response('{"id":"image"}', { status: 201 })), { id: 'image' });
    await assert.rejects(readResponse(new Response('{"errors":{"body":["Image expired."]}}', { status: 422 })), (error) => error.message === 'Image expired.' && error.fieldErrors.body[0] === 'Image expired.');
    for (const status of [401, 419]) await assert.rejects(readResponse(new Response('<html>login</html>', { status })), /another tab/);
    await assert.rejects(readResponse(new Response('too large', { status: 413 })), /server rejected/);
    await assert.rejects(readResponse(new Response('limited', { status: 429 })), /Wait a minute/);
    await assert.rejects(readResponse(new Response('<script>secret</script>', { status: 500 })), /article is still here/);
    await assert.rejects(readResponse(new Response('not JSON', { status: 200 })), /Please retry/);
});

test('an asynchronous image finds its current anchor after edits and disappears cleanly after removal', () => {
    const schema = new Schema({ nodes: {
        doc: { content: 'block+' }, text: { group: 'inline' }, paragraph: { group: 'block', content: 'inline*' },
        blogUpload: { group: 'block', atom: true, attrs: { uploadId: {} } },
    } });
    const anchor = schema.node('blogUpload', { uploadId: 'upload-1' });
    let state = EditorState.create({ schema, doc: schema.node('doc', null, [schema.node('paragraph', null, schema.text('Before')), anchor]) });
    const before = findUpload(state.doc, 'upload-1');
    assert.ok(before);
    state = state.apply(state.tr.insertText('New text ', 1));
    const moved = findUpload(state.doc, 'upload-1');
    assert.equal(moved.pos, before.pos + 9);
    state = state.apply(state.tr.delete(moved.pos, moved.pos + moved.node.nodeSize));
    assert.equal(findUpload(state.doc, 'upload-1'), null);
});
