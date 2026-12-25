const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const crypto = require('node:crypto');

const source = fs.readFileSync(path.join(__dirname, '../public/assets/program-release-preview.js'), 'utf8');
const program = Buffer.from('synthetic program archive');
const sha = crypto.createHash('sha256').update(program).digest('hex');
const project = 'a'.repeat(40);
const core = 'b'.repeat(40);
const same = {schema: 1, repository: 'fixture/site', commit: project, core,
    packages: {programm: {name: 'program.zip', sha256: sha, bytes: program.length}}};

function screen(installed = project, webcrypto = crypto.webcrypto) {
    function input() {
        return {files: [], addEventListener(event, callback) { this.read = callback; }};
    }
    const manifest = input();
    const zip = input();
    const status = {textContent: ''};
    const panel = {
        dataset: {project: installed, core, repository:'fixture/site', packageKey:'programm', packageName:'program.zip'},
        querySelector(selector) {
            return {'[data-release-manifest]':manifest,'[data-release-program]':zip,'[role="status"]':status}[selector];
        },
    };
    vm.runInNewContext(source, {document:{querySelector:()=>panel},crypto:webcrypto});
    return {
        status,
        read(file) { manifest.files = file ? [file] : []; return manifest.read(); },
        program(file) { zip.files = file ? [file] : []; return zip.read(); },
    };
}
function file(manifest) {
    const raw = JSON.stringify(manifest);
    return {size: raw.length, text: async () => raw};
}
function zip(bytes = program, name = 'program.zip') {
    return {name, size:bytes.length, arrayBuffer: async()=>bytes.buffer.slice(bytes.byteOffset,bytes.byteOffset+bytes.byteLength)};
}
test('checks real SHA-256 against chosen release and never claims installation', async()=>{
    const s = screen();
    await s.read(file(same));
    assert.match(s.status.textContent,/Programm: gleiche Versionsmarke \(installierte Dateien nicht geprüft\).*Programm-ZIP auswählen/);
    await s.program(zip());
    assert.match(s.status.textContent,/SHA-256 stimmt.*Keine Signaturprüfung und keine Installation/);
    const changed = Buffer.from(program); changed[0] ^= 1;
    await s.program(zip(changed));
    assert.match(s.status.textContent,/Nicht installieren/);
    await s.program(zip(program,'foreign.zip'));
    assert.match(s.status.textContent,/Nicht installieren/);
    await s.program({name:'program.zip',size:999999999,arrayBuffer:()=>assert.fail('unbounded reading')});
    assert.match(s.status.textContent,/Nicht installieren/);
});
test('rejects another repository and malformed metadata', async()=>{
    const s=screen('');
    await s.read(file(same));
    assert.match(s.status.textContent,/installierter Stand nicht aufgezeichnet/);
    for(const bad of [{...same,repository:'other/site'},{...same,commit:'<img>'},
        {...same,packages:{programm:{name:'wrong.zip',sha256:sha,bytes:program.length}}}]){
        await s.read(file(bad));
        assert.match(s.status.textContent,/Kein gültiger Paketnachweis/);
    }
});
test('no SHA claim when insecure browser lacks WebCrypto, stale selection ignored',async()=>{
    const s=screen(project,null);
    await s.read(file(same));
    await s.program(zip());
    assert.match(s.status.textContent,/SHA-256 im Browser nicht verfügbar/);
    let resolve;
    const stale=s.read({size:100,text:()=>new Promise(r=>resolve=r)});
    await s.read(file({...same,commit:'c'.repeat(40)}));
    resolve(JSON.stringify(same));
    await stale;
    assert.match(s.status.textContent,/Programm: abweichende Versionsmarke/);
});
