const { JSDOM } = require('jsdom');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { window } = new JSDOM('<section id="b3-run"><progress max="100"></progress><details></details>' +
    ['create','ai','stats','errors','label','error'].map(name => '<input id="b3-' + name + '">').join('') +
    ['start','resume','pause','stop'].map(name => '<button data-cmd="' + name + '"></button>').join('') +
    '</section>', { runScripts: 'outside-only' });
const actions = [];
window.fetch = async (_, { body }) => {
    const cmd = body.get('cmd');
    actions.push(cmd);
    const state = {status:'idle',start:'running',pause:'paused',resume:'running'}[cmd];
    return {json:async () => ({success:true,data:{state,percent:state==='idle'?0:22,label:'Import'}})};
};
window.eval(fs.readFileSync(__dirname + '/../admin/js/workflow.js','utf8'));
(async () => {
    for (const action of ['start','pause','resume']) {
        await new Promise(resolve => setImmediate(resolve));
        const button = window.document.querySelector('[data-cmd=' + action + ']');
        assert.equal(button.hidden, false);
        button.click();
    }
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(actions,['status','start','pause','resume']);
    assert.equal(window.document.querySelector('progress').value,22);
    window.close();
    console.log('Synchronisation OK');
})();
