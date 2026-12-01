// Testa appscript/Code.gs com Drive, propriedades e cache de mentira: node tests/appscript.js
const fs = require('fs'), path = require('path'), vm = require('vm'), crypto = require('crypto'), assert = require('assert');

const props = {}, cache = {}, files = {};
let now = Date.now(), seq = 0, tokeninfo = null;
class FakeDate extends Date { constructor(...a) { super(...(a.length ? a : [now])); } static now() { return now; } }
const file = id => ({ getId: () => id, isTrashed: () => false, setContent: c => { files[id].c = c; }, getBlob: () => ({ getDataAsString: () => files[id].c }) });
const folder = { createFile: (n, c) => { const id = 'f' + ++seq; files[id] = { n, c }; return file(id); }, getId: () => 'pasta',
  getFilesByName: n => ({ hasNext: () => Object.values(files).some(f => f.n === n) }) };
const ctx = vm.createContext({
  Date: FakeDate, Error, Logger: { log() {} },
  PropertiesService: { getScriptProperties: () => ({ getProperty: k => props[k] ?? null, setProperty: (k, v) => { props[k] = String(v); }, deleteProperty: k => { delete props[k]; } }) },
  CacheService: { getScriptCache: () => ({ get: k => cache[k] && cache[k].t > now ? cache[k].v : null, put: (k, v, s) => { cache[k] = { v, t: now + s * 1000 }; }, remove: k => { delete cache[k]; } }) },
  LockService: { getScriptLock: () => ({ tryLock: () => true, releaseLock() {} }) },
  DriveApp: { createFolder: () => folder, getFolderById: () => folder, getFileById: id => { if (!files[id]) throw new Error('sumiu'); return file(id); } },
  UrlFetchApp: { getRequest() {}, fetch: () => ({ getResponseCode: () => tokeninfo ? 200 : 400, getContentText: () => JSON.stringify(tokeninfo) }) },
  Utilities: { getUuid: () => crypto.randomUUID(), DigestAlgorithm: {}, Charset: {}, computeDigest: (a, v) => crypto.createHash('sha256').update(v).digest(), base64EncodeWebSafe: b => Buffer.from(b).toString('base64url') },
  ContentService: { MimeType: {}, createTextOutput: t => ({ setMimeType: () => t }) },
});
vm.runInContext(fs.readFileSync(path.join(__dirname, '../appscript/Code.gs'), 'utf8'), ctx);
const raw = body => JSON.parse(ctx.doPost({ postData: { contents: JSON.stringify(body) } }));
const glpi = (action, extra) => raw({ secret: props.SECRET, action, ...extra });
const uuid = () => crypto.randomBytes(16).toString('hex');
let n = 0;
const ok = (value, label) => { assert(value, label); n++; console.log('ok', label); };

for (const [p, s, i] of [['abc', 'sal', 1], ['çãé-senha-🙂', 'a1b2', 1000], ['x'.repeat(90), 'f0', 500], ['abcd-efgh-jkmn', '00112233445566778899aabbccddeeff', 20000]]) {
  ok(ctx.pbkdf2_(p, s, i) === crypto.pbkdf2Sync(p, s, i, 32, 'sha256').toString('hex'), 'PBKDF2 igual ao padrão (' + i + ')');
}

ctx.configurar();
const secret = props.SECRET; ctx.configurar();
ok(secret.length === 64 && secret === props.SECRET, 'segredo gerado uma vez só');
ok(!raw({ secret: 'errado', action: 'pull' }).ok && !raw({ secret: '', action: 'pull' }).ok && !raw({ action: 'pull' }).ok, 'GLPI sem segredo certo não entra');
ok(!ctx.api({ secret: 'x', action: 'push', entity: {} }).ok, 'a página não alcança as ações do GLPI');
const CLIENT = '1-a.apps.googleusercontent.com';
const settings = { statuses: ['Disponível', 'Danificado', 'Não localizado'], need_problems: ['Danificado'], problems: { Desktop: ['Não liga', 'Outro problema'], Tablet: ['Tela quebrada'] }, client_id: CLIENT };
ok(glpi('pull', { settings }).empty === true, 'script vazio avisa o GLPI para mandar tudo');

const school = (id, cie, pass, extra = {}) => ({ id, name: 'EE ' + id, cie, active: true, salt: 's' + id, hash: crypto.pbkdf2Sync(pass, 's' + id, 100, 32, 'sha256').toString('hex'),
  iterations: 100, version: 'v1', emails: ['escola' + id + '@educacao.sp.gov.br'], requests: [],
  machines: [{ id: id * 10 + 1, name: 'PC1', status: 'Disponível', base: 'b1', locked: false, type: 'Desktop' }, { id: id * 10 + 2, name: 'PC2', status: 'Disponível', base: 'b2', locked: true, type: 'Desktop' },
    { id: id * 10 + 3, name: 'PC3', status: 'Disponível', base: 'b3', locked: false, type: 'Desktop' }], ...extra });
glpi('push', { entity: school(1, '27054', 'senha-da-um') });
glpi('push', { entity: school(2, '27066', 'senha-da-dois') });
ok(glpi('pull', { settings }).empty === false, 'escolas recebidas');

const login = (cie, password, name = 'Ana Souza') => raw({ action: 'login', cie, password, name });
ok(/incorretos/.test(login('27054', 'errada').error), 'senha errada');
ok(login('99999', 'errada').error === login('27066', 'errada').error, 'CIE inexistente responde igual à senha errada');
ok(/incorretos/.test(login('27054', 'senha-da-dois').error), 'senha de outra escola não serve');
ok(raw({ action: 'login', cie: '27054', password: 'senha-da-um' }).name === 'EE 1', 'entra só com CIE e senha, sem nome');
const z = login('0027054', 'senha-da-um');
ok(z.ok && z.school === 'EE 1' && /incorretos/.test(login('270540', 'senha-da-um').error) && /incorretos/.test(login('000', 'senha-da-um').error), 'CIE com zero na frente entra na mesma escola');
glpi('push', { entity: school(3, '049700', 'senha-da-tres') });
ok(login('049700', 'senha-da-tres').school === 'EE 3' && login('49700', 'senha-da-tres').school === 'EE 3', 'CIE cadastrado com zero entra com e sem');
const a = login('27054', 'senha-da-um');
ok(a.ok && a.school === 'EE 1' && a.machines.every(m => [11, 12, 13].includes(m.id)), 'entra e vê só as máquinas dela');
ok(!JSON.stringify(a).includes('hash') && !JSON.stringify(a).includes('salt'), 'hash e sal não saem para a página');
ok(!Object.keys(cache).some(k => k.includes(a.token)), 'token da sessão não fica guardado');
ok(!raw({ action: 'list', token: 'x' }).ok && raw({ action: 'list', token: '' }).expired, 'sem sessão não lista');

const change = (token, items, status = 'Danificado', problems = ['Não liga'], extra = {}) => raw({ action: 'change', token, status, problems, items, ...extra });
const u = uuid();
ok(/não é da sua escola/.test(change(a.token, [{ id: 21, base: 'b1', uuid: uuid() }]).problems[0].error), 'máquina de outra escola barrada');
ok(/transferência/.test(change(a.token, [{ id: 12, base: 'b2', uuid: uuid() }]).problems[0].error), 'máquina em transferência barrada');
ok(/Mudou no GLPI/.test(change(a.token, [{ id: 11, base: 'velho', uuid: uuid() }]).problems[0].error), 'lista velha barrada');
ok(/status da lista/.test(change(a.token, [{ id: 11, base: 'b1', uuid: u }], 'Roubado').error), 'status fora da lista barrado');
ok(/problema/.test(change(a.token, [{ id: 11, base: 'b1', uuid: u }], 'Danificado', []).problems[0].error), 'Danificado exige checklist');
ok(/problema/.test(change(a.token, [{ id: 11, base: 'b1', uuid: u }], 'Danificado', ['Tela quebrada', '<b>x</b>']).problems[0].error), 'checklist de outro tipo ou inventada não vale');
ok(/problema/.test(raw({ action: 'change', token: a.token, status: 'Danificado', problems: 'x', items: [{ id: 11, base: 'b1', uuid: u }] }).problems[0].error), 'checklist malformada não quebra');
ok(a.need_problems[0] === 'Danificado' && a.checklists.Desktop.length === 2 && change(a.token, [{ id: 11, base: 'velho', uuid: uuid() }]).checklists.Desktop.length === 2, 'a página recebe as checklists, também depois de mudar');
ok(/já está/i.test(change(a.token, [{ id: 11, base: 'b1', uuid: uuid() }], 'Disponível').problems[0].error), 'mesmo status barrado');
ok(!change(a.token, Array.from({ length: 51 }, () => ({ id: 11, base: 'b1', uuid: uuid() }))).ok, 'no máximo 50 por vez');
ok(glpi('pull', { settings }).events.some(e => e.text === 'EE 1 entrou com o CIE 27054'), 'cada entrada vai para o log com escola e CIE');
const sent = change(a.token, [{ id: 11, base: 'b1', uuid: u }]);
ok(sent.done === 1 && sent.requests[0].state === 'sending' && glpi('pull', { settings }).changes[0].problems[0] === 'Não liga', 'mudança registrada com os problemas');
ok(sent.machines[0].status === 'Disponível', 'o status só muda quando o GLPI aplica');
ok(change(a.token, [{ id: 11, base: 'b1', uuid: u }]).done === 1 && glpi('pull', { settings }).changes.length === 1, 'mesmo envio repetido não duplica');
ok(/a caminho/.test(change(a.token, [{ id: 11, base: 'b1', uuid: uuid() }]).problems[0].error), 'segundo pedido da mesma máquina barrado');
const b = login('27066', 'senha-da-dois');
ok(b.requests.length === 0, 'uma escola não vê pedidos da outra');

const pulled = glpi('pull', { settings });
ok(pulled.changes[0].entity === 1 && pulled.changes[0].by === 'EE 1' && pulled.changes[0].via === 'CIE 27054', 'GLPI recebe quem pediu');
ok(glpi('pull', { settings }).changes.length === 1, 'sem confirmação, o GLPI recebe de novo');
glpi('push', { entity: school(1, '27054', 'senha-da-um', { requests: [{ uuid: u, id: 11, name: 'PC1', status: 'Danificado', reason: 'x', by: 'Ana Souza', state: 'pending', note: '', at: '2026-01-01 10:00:00' }] }) });
ok(raw({ action: 'list', token: a.token }).requests.length === 1, 'pedido não aparece duas vezes entre receber e confirmar');
glpi('ack', { uuids: [u] });
ok(glpi('pull', { settings }).changes.length === 0, 'confirmado sai da fila');
ok(change(a.token, [{ id: 11, base: 'b1', uuid: u }]).done === 1 && glpi('pull', { settings }).changes.length === 0, 'reenvio depois de confirmado não volta para a fila');

now += 20 * 60000; ok(raw({ action: 'list', token: a.token, auto: true }).ok, 'atualização automática funciona'); now += 11 * 60000;
ok(raw({ action: 'list', token: a.token }).expired, 'sessão parada cai em 30 minutos, mesmo com atualização automática');
let c = login('27054', 'senha-da-um');
for (let i = 0; i < 20; i++) { now += 25 * 60000; if (!raw({ action: 'list', token: c.token }).ok) break; }
ok(raw({ action: 'list', token: c.token }).expired, 'sessão cai depois de 8 horas');
c = login('27054', 'senha-da-um');
glpi('push', { entity: school(1, '27054', 'senha-nova-um', { version: 'v2' }) });
ok(raw({ action: 'list', token: c.token }).expired, 'trocar a senha derruba a sessão');
c = login('27054', 'senha-nova-um'); raw({ action: 'logout', token: c.token });
ok(raw({ action: 'list', token: c.token }).expired, 'sair encerra a sessão');

for (let i = 0; i < 5; i++) login('27054', 'chute' + i);
ok(/Muitas tentativas/.test(login('27054', 'senha-nova-um').error), '5 erros bloqueiam até a senha certa');
ok(login('27066', 'senha-da-dois').ok, 'bloqueio de uma escola não afeta a outra');
ok(glpi('pull', { settings }).events.some(e => /tentativas/.test(e.text)), 'bloqueio vai para o log do GLPI');
now += 16 * 60000;
ok(login('27054', 'senha-nova-um').ok, 'libera depois de 15 minutos');

const g = over => { tokeninfo = over && { aud: CLIENT, iss: 'https://accounts.google.com', email: 'Escola1@educacao.sp.gov.br', email_verified: 'true', exp: now / 1000 + 300, name: 'Ana G', ...over }; return raw({ action: 'google', credential: 'jwt' }); };
ok(!g(null).ok, 'Google: token inválido');
ok(!g({ aud: 'outro' }).ok && !g({ iss: 'mal.com' }).ok && !g({ email_verified: 'false' }).ok && !g({ exp: now / 1000 - 1 }).ok, 'Google: outro aplicativo, emissor, e-mail não verificado ou vencido');
ok(/não está liberado/.test(g({ email: 'x@gmail.com' }).error) && !g({ email: 'constructor' }).ok, 'Google: e-mail de fora');
ok(g({}).school === 'EE 1', 'Google: e-mail cadastrado entra na escola certa');

const pw = (token, current, password) => raw({ action: 'password', token, current, password });
c = login('27066', 'senha-da-dois'); let other = login('27066', 'senha-da-dois');
ok(/atual/.test(pw(c.token, 'errada', 'nova-senha-1').error) && /8 a 100/.test(pw(c.token, 'senha-da-dois', 'curta').error) && /igual/.test(pw(c.token, 'senha-da-dois', 'senha-da-dois').error), 'troca de senha: atual errada, curta e igual barradas');
ok(pw('x', 'a', 'nova-senha-1').expired, 'troca de senha exige sessão');
let t1 = pw(c.token, 'senha-da-dois', 'nova-senha-1');
ok(t1.ok && raw({ action: 'list', token: t1.token }).ok && raw({ action: 'list', token: c.token }).expired && raw({ action: 'list', token: other.token }).expired, 'trocar a senha mantém quem trocou e derruba os outros');
ok(login('27066', 'nova-senha-1').ok && !login('27066', 'senha-da-dois').ok, 'senha nova vale na hora');
let pws = glpi('pull', { settings }).passwords;
ok(pws.length === 1 && pws[0].from === 'v1' && !JSON.stringify(files).includes('nova-senha-1'), 'troca vai para o GLPI só como hash');
glpi('push', { entity: school(2, '27066', 'senha-da-dois') });
ok(login('27066', 'nova-senha-1').ok, 'envio atrasado do GLPI não desfaz a troca');
t1 = pw(login('27066', 'nova-senha-1').token, 'nova-senha-1', 'nova-senha-2');
glpi('push', { entity: school(2, '27066', 'x', { salt: pws[0].salt, hash: pws[0].hash, version: pws[0].version, iterations: 100 }) });
glpi('ack', { uuids: [pws[0].uuid] });
ok(login('27066', 'nova-senha-2').ok && glpi('pull', { settings }).passwords.length === 1, 'segunda troca no meio da sincronização não se perde');
glpi('push', { entity: school(2, '27066', 'senha-da-dois', { version: 'admin' }) });
ok(login('27066', 'senha-da-dois').ok && !login('27066', 'nova-senha-2').ok, 'senha definida pela URE vence a da escola');
now += 16 * 60000;
c = login('27066', 'senha-da-dois');
for (let i = 0; i < 5; i++) pw(c.token, 'chute' + i, 'nova-senha-9');
ok(/Muitas tentativas/.test(pw(c.token, 'senha-da-dois', 'nova-senha-9').error), 'troca de senha também tem limite de tentativas');
now += 16 * 60000;
const gs = g({});
ok(gs.google && pw(gs.token, '', 'senha-por-google').ok && login('27054', 'senha-por-google').ok, 'quem entrou com Google define a senha sem a atual');

const adm = (id, login, pass, version = 'a1') => ({ id, login, name: 'Adm ' + login, salt: 'sa', hash: crypto.pbkdf2Sync(pass, 'sa', 100, 32, 'sha256').toString('hex'), version, iterations: 100 });
const rq = (u, state = 'pending') => ({ uuid: u, number: 1, school: 'EE 1', name: 'PC1', from: 'Disponível', status: 'Danificado', plugin: 'Inativo', reason: 'x', by: 'Ana', via: 'CIE', state, note: '', at: '2026-01-01 10:00:00' });
const r1 = uuid(), r2 = uuid(), r3 = uuid();
const al = (login, password) => raw({ action: 'admin_login', login, password });
ok(!al('leo', 'x').ok, 'sem acesso criado ninguém entra como URE');
glpi('push_admin', { data: { admins: [adm(7, 'leo', 'senha-da-ure-7')], requests: [rq(r1), rq(r2), rq(r3, 'applied')] } });
ok(al('leo', 'errada').error === al('ninguem', 'errada').error && !al('__proto__', 'x').ok, 'URE: senha errada e usuário inexistente respondem igual');
const WHO = { person: 'Ana de Souza', doc_type: 'CPF', doc: '529.982.247-25' };
const tr = (token, items, kind = 'ure', who = {}, id = uuid()) => raw({ action: 'transfer', token, uuid: id, kind, items, ...WHO, ...who });
const rgDigit = b => { const s = [...b].reduce((t, d, i) => t + d * (i + 2), 0), v = (11 - s % 11) % 11; return v === 10 ? 'X' : String(v); };
ok(ctx.document_('CPF', '52998224725') === '52998224725' && ctx.document_('RG', '24.678.131-' + rgDigit('24678131')) === '24678131' + rgDigit('24678131'), 'CPF e RG válidos aceitos');
ok([...Array(400).keys()].every(i => { const b = String(10000007 + i * 7919); try { return ctx.document_('RG', b + rgDigit(b)).length === 9; } catch (e) { return false; } }), 'RG com dígito de 0 a 9 e X');
const bad = (t, d) => { try { ctx.document_(t, d); return false; } catch (e) { return true; } };
ok(['52998224724', '11111111111', '123', '', null, '5299822472X'].every(d => bad('CPF', d)) && ['246781319'.replace(/.$/, rgDigit('24678131') === '1' ? '2' : '1'), '111111111', '1234567', '', 'XXXXXXXXX', undefined].every(d => bad('RG', d)) && bad('CNH', '52998224725'), 'CPF e RG falsos barrados');
glpi('push', { entity: school(1, '27054', 'senha-por-google', { version: 'v9', machines: [
  { id: 11, name: 'PC1', status: 'Disponível', base: 'b1', locked: false, type: 'Desktop', move: '' },
  { id: 12, name: 'PC2', status: 'Em manutenção', base: 'b2', locked: true, type: 'Desktop', move: 'tech', where: 'Na assistência técnica' },
  { id: 13, name: 'PC3', status: 'Disponível', base: 'b3', locked: false, type: 'Desktop', move: '' },
  { id: 14, name: 'PC4', status: 'Em manutenção', base: 'b4', locked: true, type: 'Desktop', move: 'ure', where: 'Na URE' }] }) });
let ts = login('27054', 'senha-por-google');
ok(ts.ok && tr('x', [{ id: 11, base: 'b1' }]).expired, 'transferir exige sessão');
ok(/onde/.test(tr(ts.token, [{ id: 11, base: 'b1' }], 'casa').error) && /nome completo/.test(tr(ts.token, [{ id: 11, base: 'b1' }], 'ure', { person: 'Ana' }).error) && /nome completo/.test(tr(ts.token, [{ id: 11, base: 'b1' }], 'ure', { person: 'Ana 123' }).error) && /CPF inválido/.test(tr(ts.token, [{ id: 11, base: 'b1' }], 'ure', { doc: '1' }).error) && !tr(ts.token, []).ok, 'transferir: destino, nome, documento e seleção obrigatórios');
ok(!tr(ts.token, Array.from({ length: 51 }, () => ({ id: 11, base: 'b1' }))).ok, 'transferir: no máximo 50');
let t0 = tr(ts.token, [{ id: 11, base: 'b1' }, { id: 14, base: 'b4' }]);
ok(t0.done === 0 && /Na URE/.test(t0.problems[0].error) && glpi('pull', { settings }).moves.length === 0, 'transferir é tudo ou nada');
ok(tr(ts.token, [{ id: 21, base: 'b1' }]).done === 0 && tr(ts.token, [{ id: 11, base: 'velho' }]).done === 0 && tr(ts.token, [{ id: 11, base: 'b1' }, { id: 11, base: 'b1' }]).done === 0, 'transferir: outra escola, lista velha e repetida barradas');
const tu = uuid();
t0 = tr(ts.token, [{ id: 11, base: 'b1' }], 'tech', {}, tu);
ok(t0.done === 1 && tr(ts.token, [{ id: 11, base: 'b1' }], 'tech', {}, tu).done === 1 && glpi('pull', { settings }).moves.length === 1, 'transferência registrada; repetir o envio não duplica');
ok(glpi('pull', { settings }).moves[0].person === 'ANA DE SOUZA' && glpi('pull', { settings }).moves[0].doc === '52998224725' && !JSON.stringify(t0).includes('52998224725'), 'documento vai só para o GLPI, nunca de volta para a página');
ok(/a caminho/.test(change(ts.token, [{ id: 11, base: 'b1', uuid: uuid() }]).problems[0].error) && tr(ts.token, [{ id: 11, base: 'b1' }]).done === 0, 'máquina em transferência não muda nem transfere de novo');
const bk = (id, base, status = 'Disponível', problems = []) => change(ts.token, [{ id, base, uuid: uuid() }], status, problems, { back: true });
ok(/Não está/.test(bk(13, 'b3').problems[0].error) && /Não está/.test(bk(14, 'b4').problems[0].error), 'retorno só de quem está na assistência');
ok(/problema/.test(bk(12, 'b2', 'Danificado').problems[0].error), 'retorno Danificado exige checklist');
ok(!change(ts.token, [{ id: 12, base: 'b2', uuid: uuid() }, { id: 13, base: 'b3', uuid: uuid() }], 'Disponível', [], { back: true }).ok, 'retorno é aparelho por aparelho');
ok(bk(12, 'b2').done === 1 && glpi('pull', { settings }).changes.slice(-1)[0].back === true, 'retorno vai para o GLPI');
glpi('ack', { uuids: glpi('pull', { settings }).moves.concat(glpi('pull', { settings }).changes).map(x => x.uuid) });
ok(glpi('pull', { settings }).moves.length === 0, 'transferência confirmada sai da fila');
const idn = (items, id = uuid(), token = ts.token) => raw({ action: 'ident', token, uuid: id, items });
ok(idn([{ id: 11, number: 5 }], uuid(), 'x').expired && !idn([{ id: 21, number: 5 }]).ok && !idn([]).ok && !idn([{ id: 11, number: 5 }], 'x').ok, 'identificar exige sessão, máquina da escola e pedido válido');
ok(['abc', '-1', '0', '1.5', '1234567', {}].every(n => /números/.test(idn([{ id: 11, number: n }]).error)), 'identificação só aceita número de 1 a 999999');
const iu = uuid();
let ir = idn([{ id: 11, number: '007' }, { id: 13, number: 8 }], iu);
ok(ir.ok && ir.machines.find(m => m.id === 11).ident === 7 && ir.machines.find(m => m.id === 13).ident === 8, 'identificação aparece na hora');
ok(idn([{ id: 11, number: 7 }], iu).ok && glpi('pull', { settings }).idents.length === 1, 'envio repetido não duplica');
ok(/já está/.test(idn([{ id: 14, number: 7 }]).error) && /já está/.test(idn([{ id: 12, number: 9 }, { id: 14, number: 9 }]).error), 'número repetido na escola barrado, até antes de chegar no GLPI');
ir = idn([{ id: 11, number: 8 }, { id: 13, number: 7 }]);
ok(ir.ok && ir.machines.find(m => m.id === 11).ident === 8, 'dá para inverter os números de duas máquinas');
ok(idn([{ id: 11, number: '' }]).ok && idn([{ id: 14, number: 8 }]).ok, 'tirar o número libera para outra máquina');
ok(raw({ action: 'list', token: ts.token }).machines.every(m => Number.isInteger(m.ident)), 'lista sempre com identificação numérica');
glpi('ack', { uuids: glpi('pull', { settings }).idents.map(x => x.uuid) });
ok(glpi('pull', { settings }).idents.length === 0, 'identificação confirmada sai da fila');
const fresh = uuid(), fs1 = login('27054', 'senha-por-google');
raw({ action: 'transfer', token: fs1.token, uuid: fresh, kind: 'ure', items: [{ id: 13, base: 'b3' }], ...WHO });
const early = al('leo', 'senha-da-ure-7');
ok(!JSON.stringify(early).includes('52998224725'), 'documento não aparece no acesso da URE');
ok(early.requests[0].uuid === fresh && early.requests[0].state === 'arriving' && early.requests[0].school === 'EE 1', 'URE vê o pedido na hora, antes do GLPI buscar');
ok(raw({ action: 'admin_decide', token: early.token, approve: true, requests: [fresh] }).done === 0, 'pedido que o GLPI ainda não conferiu não pode ser decidido');
glpi('ack', { uuids: [fresh] });
const ad = al('LEO', 'senha-da-ure-7');
ok(ad.ok && ad.requests.length === 3 && !JSON.stringify(ad).includes('hash'), 'URE entra e vê os pedidos, sem hash');
const school1 = login('27066', 'senha-da-dois');
ok(raw({ action: 'admin_list', token: school1.token }).expired && raw({ action: 'admin_decide', token: school1.token, approve: true, requests: [r1] }).expired, 'sessão de escola não aprova');
ok(raw({ action: 'list', token: ad.token }).expired && raw({ action: 'change', token: ad.token, items: [] }).expired, 'sessão da URE não vira sessão de escola');
const ad2 = al('leo', 'senha-da-ure-7');
ok(!raw({ action: 'admin_decide', token: ad2.token, approve: false, requests: [r1] }).ok && !raw({ action: 'admin_decide', token: ad2.token, approve: true, requests: [] }).ok, 'recusa exige motivo e seleção');
let dec = raw({ action: 'admin_decide', token: ad2.token, approve: true, requests: [r1, r1, r3, uuid()] });
ok(dec.done === 1 && dec.skipped === 3 && dec.requests[0].state === 'approving', 'decide só o que está pendente, uma vez');
ok(raw({ action: 'admin_decide', token: ad2.token, approve: false, note: 'n', requests: [r1] }).done === 0, 'segunda decisão do mesmo pedido não entra');
const ds = glpi('pull', { settings }).decisions;
ok(ds.length === 1 && ds[0].user === 7 && ds[0].version === 'a1' && ds[0].approve === true, 'decisão vai para o GLPI com quem decidiu');
glpi('ack', { uuids: [ds[0].uuid] });
ok(glpi('pull', { settings }).decisions.length === 0, 'decisão confirmada sai da fila');
ok(raw({ action: 'push_admin', data: { admins: [] } }).ok === false && raw({ action: 'admin_list', token: ad2.token }).ok, 'página não grava administradores');
const un = (u, token = ad2.token) => raw({ action: 'admin_undo', token, request: u });
glpi('push_admin', { data: { admins: [adm(7, 'leo', 'senha-da-ure-7')], requests: [{ ...rq(r1, 'applied'), undo: true }, { ...rq(r2, 'applied'), undo: false }, rq(r3, 'applied')] } });
ok(un(r1, 'x').expired && un(r1, school1.token).expired && !un(r2).ok && !un(r3).ok && !un(uuid()).ok, 'desfazer: só a URE e só o que o GLPI permite');
const ur = un(r1);
ok(ur.ok && ur.requests.find(r => r.uuid === r1).state === 'undoing' && un(r1).ok && glpi('pull', { settings }).decisions.length === 1, 'desfazer registrado uma vez só');
ok(glpi('pull', { settings }).decisions[0].undo === true && glpi('pull', { settings }).decisions[0].user === 7, 'desfazer vai para o GLPI com quem pediu');
glpi('ack', { uuids: glpi('pull', { settings }).decisions.map(x => x.uuid) });
glpi('push_admin', { data: { admins: [adm(7, 'leo', 'senha-da-ure-7', 'a2')], requests: [] } });
ok(raw({ action: 'admin_list', token: ad2.token }).expired, 'trocar a senha da URE derruba a sessão');
for (let i = 0; i < 5; i++) al('leo', 'chute' + i);
ok(/Muitas/.test(al('leo', 'senha-da-ure-7').error), 'URE também bloqueia depois de 5 erros');
now += 16 * 60000;
const ad3 = al('leo', 'senha-da-ure-7');
glpi('push_admin', { data: { admins: [], requests: [] } });
ok(ad3.ok && raw({ action: 'admin_list', token: ad3.token }).expired, 'remover o acesso derruba na hora');

c = login('27066', 'senha-da-dois');
glpi('push', { entity: { id: 2, active: false } });
ok(raw({ action: 'list', token: c.token }).expired && !login('27066', 'senha-da-dois').ok, 'desativar a escola derruba e impede entrar');
ok(Object.values(files).find(f => f.n === 'escola_2.json').c === 'null', 'desativar apaga os dados da escola no Drive');
glpi('push', { entity: school(1, '27054', 'senha-final-um', { version: 'v10', month: '2026-12', month_name: 'dezembro de 2026', machines: [
  { id: 1, name: 'A', type: 'Desktop', status: 'Disponível', base: 'x', locked: false, checked: false },
  { id: 2, name: 'B', type: 'Desktop', status: 'Inservível', base: 'y', locked: false, checked: false },
  { id: 3, name: 'C', type: 'Desktop', status: 'Em manutenção', base: 'z', locked: true, move: 'tech', checked: false }] }) });
c = login('27054', 'senha-final-um');
ok(c.month === undefined && c.machines[0].checked === undefined && /só a URE/.test(change(c.token, [{ id: 2, base: 'y', uuid: uuid() }], 'Disponível', []).problems[0].error), 'Inservível não muda pela página');
ok(/só a URE/.test(JSON.stringify(tr(c.token, [{ id: 2, base: 'y' }], 'tech'))), 'Inservível não transfere pela página');
ok(raw({ action: 'check', token: c.token, uuid: uuid(), month: '2026-12', ids: [1] }).ok === false, 'escola não confirma inventário');
glpi('push_admin', { data: { admins: [adm(7, 'leo', 'senha-da-ure-7')], requests: [], stats: { month: 'dezembro', schools: [{ id: 1, name: 'EE 1' }], away: [], late: 30, problems: [] } } });
now += 16 * 60000;
const iv = al('leo', 'senha-da-ure-7'); c = login('27054', 'senha-final-um');
ok(iv.stats.late === 30 && c.stats === undefined, 'painel só para a URE');
const cu = uuid(), inv = (action, extra = {}, token = iv.token) => raw({ action, token, entity: 1, ...extra });
const chk = (ids, u2 = uuid(), month = '2026-12') => inv('admin_check', { uuid: u2, month, ids });
ok(inv('admin_inventory', {}, c.token).expired && inv('admin_check', { uuid: uuid(), month: '2026-12', ids: [1] }, c.token).expired && inv('admin_missing', {}, c.token).expired, 'sessão de escola não alcança o inventário');
ok(!inv('admin_inventory', { entity: 2 }).ok && !inv('admin_inventory', { entity: 'x' }).ok && !inv('admin_inventory', { entity: null }).ok, 'só escola do painel');
ok(inv('admin_inventory').machines.length === 3 && inv('admin_inventory').month === '2026-12', 'URE vê as máquinas da escola');
ok(!chk([1], uuid(), '2026-11').ok && !chk([]).ok && !chk('x').ok && !chk([1], 'x').ok, 'confirmação malformada ou de outro mês barrada');
const k1 = chk([1, 1, 3, 21], cu);
ok(k1.ok && k1.machines.find(m => m.id === 1).checked && !k1.machines.find(m => m.id === 3).checked, 'confirmação aparece na hora, só do que está na escola');
chk([1], cu); chk([1]);
let cks = glpi('pull', { settings }).checks;
ok(cks.length === 1 && cks[0].ids.join() === '1' && cks[0].entity === 1 && cks[0].user === 7 && cks[0].version === 'a1', 'confirmação vai para o GLPI uma vez, com quem fez');
glpi('ack', { uuids: [cu] });
ok(glpi('pull', { settings }).checks.length === 0, 'confirmação recebida sai da fila');
glpi('pull', { settings: { ...settings, statuses: ['Disponível', 'Danificado', 'Não localizado'] } });
ok(!inv('admin_missing', { item: { id: 2, base: 'y', uuid: uuid() } }).ok && !inv('admin_missing', { item: { id: 1, base: 'velho', uuid: uuid() } }).ok && !inv('admin_missing').ok, 'não achei: Inservível, lista velha ou vazio barrados');
const ms = inv('admin_missing', { item: { id: 1, base: 'x', uuid: uuid() } });
const mc = glpi('pull', { settings }).changes.filter(x => x.user);
ok(ms.ok && ms.busy.join() === '1' && mc.length === 1 && mc[0].status === 'Não localizado' && mc[0].user === 7 && mc[0].via === 'URE', 'não achei vira Não localizado no nome da URE');

const id = Object.keys(files).find(k => files[k].n === 'saida.json'), old = ctx.DriveApp.getFileById;
ctx.DriveApp.getFileById = k => { if (k === id) throw new Error('Drive fora'); return old(k); };
ok(!glpi('pull', { settings }).ok, 'falha do Drive não vira fila vazia');
console.log(n + ' testes passaram');
