const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/app.js'), 'utf8');

const firstScroll = {
    scrollLeft: 137,
    scrollTop: 9,
    querySelector: () => null
};
const replacementScroll = { scrollLeft: 0, scrollTop: 0 };
const elements = new Map([
    ['.timeline-scroll', firstScroll]
]);

const element = id => ({
    id,
    replaceWith(incoming) {
        elements.set(`#${id}`, incoming);
        if (id === 'timeline') elements.set('.timeline-scroll', replacementScroll);
    }
});
elements.set('#timeline', element('timeline'));
elements.set('#node-editor', element('node-editor'));

const document = {
    querySelector: selector => elements.get(selector) ?? null,
    createElement: tagName => {
        assert.equal(tagName, 'template');
        let html = '';
        return {
            set innerHTML(value) { html = value; },
            content: {
                querySelector(selector) {
                    const match = html.match(/<section[^>]*\bid="([^"]+)"/);
                    return match && `#${match[1]}` === selector ? { id: match[1] } : null;
                }
            }
        };
    }
};

const context = { document };
vm.runInNewContext(source, context);
assert.ok(context.StorytellerTimeline, 'timeline helpers are not exposed for regression testing');

const replaced = context.StorytellerTimeline.applyTimelineFragments({
    timeline: '<section class="panel" id="timeline"><div class="timeline-scroll"></div></section>',
    editor: '<section class="panel" id="node-editor"><form></form></section>'
});
assert.equal(replaced, true);
assert.notEqual(elements.get('#timeline').id, undefined);
assert.notEqual(elements.get('#node-editor').id, undefined);
assert.equal(replacementScroll.scrollLeft, 137, 'horizontal scroll position was not preserved');
assert.equal(replacementScroll.scrollTop, 9, 'vertical scroll position was not preserved');

const currentTimeline = elements.get('#timeline');
const currentEditor = elements.get('#node-editor');
assert.equal(context.StorytellerTimeline.applyTimelineFragments({ timeline: '<div></div>', editor: '' }), false);
assert.equal(elements.get('#timeline'), currentTimeline, 'invalid timeline fragment replaced the current element');
assert.equal(elements.get('#node-editor'), currentEditor, 'invalid editor fragment replaced the current element');

assert.match(source, /document\.addEventListener\('click'/);
assert.match(source, /document\.addEventListener\('submit'/);
assert.match(source, /body\.append\(submitter\.name, submitter\.value\)/);
console.log('PASS: timeline fragment replacement, scroll restoration, delegated handlers and submitter fields');
