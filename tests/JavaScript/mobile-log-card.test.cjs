const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { webcrypto } = require('node:crypto');
const { File } = require('node:buffer');
const { test } = require('node:test');
const assert = require('node:assert/strict');

// Exercise the shipped script with controlled DOM/network boundaries. No server or AI calls.
function setup() {
    const elements = new Map();
    const notices = [];
    const urls = new Map();
    const crops = [];
    function element(id) {
        if (elements.has(id)) return elements.get(id);
        const classes = new Set();
        const attributes = new Map();
        const el = { value: '', disabled: false, textContent: '', dataset: {},
            classList: { add: x => classes.add(x), remove: x => classes.delete(x), contains: x => classes.has(x), toggle(x,on) { if(on) classes.add(x); else classes.delete(x); } },
            setAttribute(k,v) { attributes.set(k,String(v)); }, getAttribute: k=>attributes.get(k), getBoundingClientRect:()=>({}),
            addEventListener() {}, focus() {}, click() {}, querySelectorAll: () => [],
        };
        elements.set(id, el);
        return el;
    }
    element('mobileLogCardApp').dataset = { workorderId: '1', photoUrl: '/photo', dataUrl: '/data',
        rowUrlTemplate: '/card/__CARD__/rows/__ROW__', variantUrlTemplate: '/card/__CARD__/rows/__ROW__/variant',
        assemblyUrlTemplate: '/card/__CARD__/rows/__ROW__/assembly' };
    const apply = element('apply');
    const retake = element('retake');
    const document = { getElementById: element, querySelector: selector => {
        if (selector === '[data-apply-recognition]') return apply;
        if (selector === '[data-retake-recognition]') return retake;
        return null;
    }, querySelectorAll: () => [], addEventListener() {}, createElement: () => {
        const canvas={width:0,height:0};
        canvas.getContext=()=>({drawImage(image,...coordinates){canvas.frame=image.frame; crops.push(coordinates);}});
        canvas.toBlob=callback=>callback(new Blob([JSON.stringify({frame:canvas.frame,width:canvas.width,height:canvas.height})],{type:'image/jpeg'}));
        return canvas;
    } };
    const window = { crypto: webcrypto, notify: (message, type) => notices.push({ message, type }),
        confirmDialog: async () => true, bootstrap: { Modal: class {
            show() { element('mobileLogCardRecognition').classList.add('show'); }
            hide() { element('mobileLogCardRecognition').classList.remove('show'); }
        } }, matchMedia:()=>({matches:true}), addEventListener() {}, setTimeout };
    class FixtureImage {
        set src(url) { this.file=urls.get(url); }
        async decode() {
            if(this.file.unreadable) throw Error('unreadable fixture');
            this.naturalWidth=this.file.width||640;this.naturalHeight=this.file.height||480;this.frame=this.file.frame;
        }
    }
    const context = { document, window, FormData, Blob, File, Image:FixtureImage,
        URL:{createObjectURL(file){const key=`fixture:${urls.size}-${Math.random()}`;urls.set(key,file);return key;},revokeObjectURL:key=>urls.delete(key)}, AbortController, Uint8Array,
        HTMLElement: class {}, setTimeout, clearTimeout, fetch: async () => { throw Error('Unexpected fetch'); } };
    vm.createContext(context);
    const source = fs.readFileSync(path.join(__dirname, '../../public/js/mobile-log-card.js'), 'utf8')
        .replace(/    loadCard\(\);\s*\}\)\(\);\s*$/, `    globalThis.qa = {
            uploadPhoto, retakeRecognitionPhoto, applyRecognition, changeVariant, restoreDraft, draftRowPayload, renderDraftChoices,
            state: () => ({ pendingRecognitionFile, recognitionTarget }),
            set: (data, target) => { cardData=data; recognitionTarget=target; }
        };
    })();`);
    vm.runInContext(source, context);
    assert.ok(context.qa, 'script test boundary installed');
    const row = { index: 1, component: { component_id: 1, part_number: 'PN-TEST' }, variants: [] };
    const data = { exists: true, log_card_id: 1, rows: [row] };
    context.qa.set(data, { type: 'saved', row: 1, element: element('row') });
    return { context, qa: context.qa, element, notices, apply, retake, data, crops };
}
const response = payload => ({ ok: true, redirected: false, json: async () => payload });
const recognition = serial => response({ recognition: { part_numbers: ['PN-TEST'], serial_numbers: [serial], confidence: 'high' } });
const photo = text => Object.assign(new Blob([text], { type: 'image/jpeg' }),{frame:text});

test('late response from the previous capture cannot overwrite the new photo numbers', async () => {
    const s = setup();
    let finishOld, started;
    const ready=new Promise(resolve=>{started=resolve;});
    s.context.fetch = () => { started(); return new Promise(resolve => { finishOld=resolve; }); };
    const old = s.qa.uploadPhoto(photo('frame A'));
    await ready;
    s.qa.retakeRecognitionPhoto();
    const newer = photo('frame B');
    s.context.fetch = async () => recognition('SN-B');
    await s.qa.uploadPhoto(newer);
    const prepared=s.qa.state().pendingRecognitionFile;
    // Deliberately emulate a transport that still delivers a response after abort.
    finishOld(recognition('SN-A'));
    await old;
    assert.equal(s.element('recognizedSerialNumber').value, 'SN-B');
    assert.equal(s.qa.state().pendingRecognitionFile, prepared);
    assert.equal(JSON.parse(await prepared.text()).frame,'frame B');
});

test('late failure from the previous capture does not disable the current confirmation', async () => {
    const s = setup();
    let failOld, started;
    const ready=new Promise(resolve=>{started=resolve;});
    s.context.fetch = () => {started();return new Promise((_, reject) => { failOld=reject; });};
    const old = s.qa.uploadPhoto(photo('frame A'));
    await ready;
    s.qa.retakeRecognitionPhoto();
    s.context.fetch = async () => recognition('SN-B');
    await s.qa.uploadPhoto(photo('frame B'));
    failOld(Error('old request failed'));
    await old;
    assert.equal(s.apply.disabled, false);
    assert.equal(s.element('recognizedSerialNumber').value, 'SN-B');
    assert.equal(s.notices.some(n => n.message === 'old request failed'), false);
});

test('confirmation retry reuses one upload key after the server saved but its response was lost', async () => {
    const s = setup();
    s.context.fetch = async () => recognition('SN-A');
    await s.qa.uploadPhoto(photo('one frame'));
    const keys=[];
    s.context.fetch = async (url, options) => {
        if (url === '/photo') {
            keys.push(options.body.get('upload_id'));
            if (keys.length === 1) throw Error('lost acknowledgement');
            return response({ success: true });
        }
        return response({ ok: true, data: s.data });
    };
    await s.qa.applyRecognition();
    assert.ok(s.qa.state().pendingRecognitionFile);
    await s.qa.applyRecognition();
    assert.equal(keys.length, 2);
    assert.match(keys[0], /^[a-f0-9]{64}$/);
    assert.equal(keys[1], keys[0]);
    assert.equal(s.qa.state().pendingRecognitionFile, null);
});

test('retake and a second Confirm cannot change the target while confirmation is being saved', async () => {
    const s = setup();
    s.context.fetch = async () => recognition('SN-A');
    const file=photo('one frame');
    await s.qa.uploadPhoto(file);
    const prepared=s.qa.state().pendingRecognitionFile;
    let finishSave, posts=0;
    s.context.fetch = async url => {
        if (url === '/photo') { posts++; return new Promise(resolve => { finishSave=resolve; }); }
        return response({ ok: true, data: s.data });
    };
    const saving=s.qa.applyRecognition();
    assert.equal(s.retake.disabled, true);
    s.qa.retakeRecognitionPhoto();
    await s.qa.applyRecognition();
    assert.equal(s.qa.state().pendingRecognitionFile, prepared);
    assert.equal(posts, 1);
    finishSave(response({ success: true }));
    await saving;
    assert.equal(s.retake.disabled, false);
});

test('retrying a failed row update after photo acknowledgement does not upload the photo again', async () => {
    const s=setup();
    s.context.fetch=async () => recognition('SN-A');
    await s.qa.uploadPhoto(photo('one frame'));
    let photos=0, patches=0;
    s.context.fetch=async (url, options) => {
        if (url === '/photo') { photos++; return response({ success: true }); }
        if (options.method === 'PATCH' && ++patches === 1) throw Error('row update failed');
        return response({ ok:true, data:s.data });
    };
    await s.qa.applyRecognition();
    await s.qa.applyRecognition();
    assert.equal(photos,1);
    assert.equal(patches,2);
});

for (const action of ['changeVariant']) {
    test(`${action} reloads confirmed data after a failed update`, async () => {
        const s=setup();
        const calls=[];
        s.context.fetch=async (url, options) => {
            calls.push([url, options.method]);
            if (options.method === 'PATCH') throw Error('update failed');
            return response({ data:s.data });
        };
        const control={ value:'2', options:[{textContent:'new choice'}], selectedIndex:0, closest:()=>({dataset:{savedRow:'1'}}) };
        await s.qa[action](control);
        assert.equal(calls.length,2);
        assert.deepEqual(calls[1],['/data','GET']);
        assert.match(s.element('mobileLogCardContent').innerHTML,/PN-TEST/);
        assert.equal(s.notices.at(-1).type,'error');
    });
}

test('restored creation draft ignores legacy ASSY and always sends an explicit bare part', () => {
    const s=setup();
    const option=s.element('option');
    option.value=encodeURIComponent(JSON.stringify({component_id:1,part_number:'PN-TEST',assembly_choices:[{option_id:99}]}));
    option.querySelector=()=>s.element('mark');option.closest=()=>s.element('slot');
    const card={dataset:{groupKey:'manual-1',manualId:'1',draftKind:'choices'},classList:{toggle(){}},querySelector:selector=> {
        if (selector === '.draft-serial') return s.element('draft-serial');
        if (selector === '.mobile-draft-details-slot') return s.element('details');
        return option.getAttribute('aria-pressed')==='true'?option:null;
    },querySelectorAll:()=>[option]};
    s.element('mobileLogCardContent').querySelectorAll=()=>[card];
    s.qa.restoreDraft({version:1,rows:[{key:'manual-1',included:true,componentId:1,serial:'SN',assemblies:[{componentId:1,value:'99'}]}]});
    const row=s.qa.draftRowPayload(card);
    assert.equal(row.assy_selection_explicit,'1');
    assert.equal(row.manual_part_group_choice,'component');
    assert.equal(row.assy_option_id,null);
    assert.equal(row.manual_part_group_id,null);
    assert.equal(row.serial_number,'SN');
});

test('portrait preparation is centred 4 by 3 and OCR/Confirm/retry use identical prepared bytes',async()=>{
    const s=setup();const original=Object.assign(photo('portrait'),{width:480,height:640});
    const sent=[];
    s.context.fetch=async(url,options)=>{
        if(url==='/photo') {sent.push(await options.body.get('photo').text());return options.body.get('recognize')==='1'?recognition('SN'):response({success:true});}
        return response({data:s.data});
    };
    await s.qa.uploadPhoto(original);
    const prepared=s.qa.state().pendingRecognitionFile;
    assert.deepEqual(JSON.parse(await prepared.text()),{frame:'portrait',width:480,height:360});
    assert.deepEqual(s.crops[0],[0,140,480,360,0,0,480,360]);
    await s.qa.applyRecognition();
    assert.equal(sent.length,2);assert.equal(sent[0],sent[1]);
});

test('Retake followed by camera Cancel retains the current prepared photo and numbers',async()=>{
    const s=setup();s.context.fetch=async()=>recognition('KEEP');
    await s.qa.uploadPhoto(photo('one'));
    const prepared=s.qa.state().pendingRecognitionFile;
    s.qa.retakeRecognitionPhoto();
    assert.equal(s.qa.state().pendingRecognitionFile,prepared);
    assert.equal(s.element('recognizedSerialNumber').value,'KEEP');
    assert.equal(s.element('mobileLogCardRecognition').classList.contains('show'),true);
});

test('unreadable photo is not uploaded or confirmable',async()=>{
    const s=setup();let posts=0;s.context.fetch=async()=>{posts++;return recognition('WRONG');};
    await s.qa.uploadPhoto(Object.assign(photo('invalid'),{unreadable:true}));
    assert.equal(posts,0);assert.equal(s.apply.disabled,true);
    assert.equal(s.qa.state().pendingRecognitionFile,null);
});
