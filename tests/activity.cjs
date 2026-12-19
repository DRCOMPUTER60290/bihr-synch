const {JSDOM}=require('jsdom'),assert=require('node:assert/strict')
const dom=new JSDOM('<div class="bihr-activity"><button class="bihr-reload"></button><span class="bihr-updated"></span>'+['products','images','prices','stock'].map(key=>'<a data-job="'+key+'"><strong></strong><progress max="100"></progress><small></small></a>').join('')+'</div>',{runScripts:'outside-only',pretendToBeVisual:true})
const w=dom.window,$=w.jQuery=require('jquery')(w)
w.bihrProgressData={nonce:'fixture',ajaxurl:'/test'}
let request
$.ajax=opts=>{assert.equal(opts.data.action,'bihrwi_tasks');request=$.Deferred();return request}
w.eval(require('fs').readFileSync('admin/js/tasks.js','utf8'))
setTimeout(()=>{
request.resolve({success:true,data:{products:{total:100,success:20,failed:2},images:{total:68131,done:0,failed:48},stock:{total:20,success:5,failed:2,active:true},prices:{active:true},cron:true}})
assert.equal($('[data-job=products] progress').val(),22)
assert.equal($('[data-job=images] progress').val(),0)
assert.match($('[data-job=images] small').text(),/48 en erreur/)
assert.equal($('[data-job=stock] progress').val(),35)
assert.match($('[data-job=prices] strong').text(),/en cours/)
$('.bihr-reload').trigger('click')
request.reject()
assert.match($('.bihr-updated').text(),/non actualisées/)
dom.window.close()
console.log('Panneau OK')
},100)
