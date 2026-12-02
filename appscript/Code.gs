/**
 * [URE] Inventário de Ativos: página das escolas (Google Apps Script).
 *
 * O GLPI fica em rede interna, então o Google nunca chama o GLPI: é o GLPI que chama este script
 * para enviar as máquinas (push), buscar os pedidos (pull) e confirmar que os guardou (ack).
 * Aqui nada muda status: a página só registra; quem confere tudo de novo e aplica é o GLPI.
 *
 * No Drive ficam um arquivo por escola, um índice e a fila de saída. Senhas chegam do GLPI já como
 * hash com sal. O segredo fica nas propriedades do script, nunca neste arquivo.
 *
 * Funções sem "_" no fim podem ser chamadas pela página: só configurar, doGet, doPost e api.
 */
var FOLDER_NAME = 'Inventário de Ativos - página das escolas';
var MAX_FAILS = 5;
var LOCK_MINUTES = 15;
var IDLE_SECONDS = 30 * 60;
var SESSION_HOURS = 8;
var MAX_ITEMS = 50;
var MAX_OUTBOX = 2000;
var MAX_EVENTS = 300;
// Mudou o que é guardado de cada escola: o GLPI envia todas de novo, uma vez.
var FORMAT = '2';

/** Rode uma vez pelo editor: cria a pasta e o segredo e mostra o segredo no registro. */
function configurar() {
  var props = PropertiesService.getScriptProperties();
  if (!props.getProperty('FOLDER_ID')) {
    props.setProperty('FOLDER_ID', DriveApp.createFolder(FOLDER_NAME).getId());
  }
  if (!props.getProperty('SECRET')) {
    props.setProperty('SECRET', (Utilities.getUuid() + Utilities.getUuid()).replace(/-/g, ''));
  }
  // Só para o Google pedir já a autorização usada pelo botão "Entrar com Google".
  UrlFetchApp.getRequest('https://oauth2.googleapis.com/tokeninfo');
  Logger.log('Segredo para colar no GLPI: ' + props.getProperty('SECRET'));
}

function doGet() {
  return HtmlService.createHtmlOutputFromFile('Index')
    .setTitle('Máquinas da escola')
    .addMetaTag('viewport', 'width=device-width, initial-scale=1');
}

function doPost(e) {
  try {
    var body = JSON.parse(e.postData.contents);
    return json_(body && body.secret !== undefined ? glpi_(body) : public_(body));
  } catch (error) {
    return json_(failure_(error));
  }
}

/** Chamada da página quando aberta pelo endereço do próprio script. */
function api(body) {
  try {
    return public_(body);
  } catch (error) {
    return failure_(error);
  }
}

// ---------------------------------------------------------------- página

function public_(body) {
  switch (String(body && body.action || '')) {
    case 'boot':
      return { ok: true, client_id: settings_().client_id || '' };
    case 'login':
      return login_(body);
    case 'google':
      return google_(body);
    case 'admin_login':
      return adminLogin_(body);
    case 'admin_list':
      return adminList_(adminSession_(body.token, body.auto === true));
    case 'admin_decide':
      return adminDecide_(adminSession_(body.token), body);
    case 'admin_undo':
      return adminUndo_(adminSession_(body.token), body);
    case 'admin_open':
      return list_(adminSchool_(adminSession_(body.token, body.auto === true), body));
    case 'admin_notice':
      return adminNotice_(adminSession_(body.token), body);
    case 'admin_notice_remove':
      return adminNoticeRemove_(adminSession_(body.token), body);
    case 'admin_search':
      return adminSearch_(adminSession_(body.token), body);
    case 'admin_history':
      return adminHistory_(adminSession_(body.token), body);
    case 'list':
      return list_(session_(body.token, body.auto === true));
    case 'change':
      return change_(member_(body), body);
    case 'ident':
      return ident_(member_(body), body);
    case 'transfer':
      return transfer_(member_(body), body);
    case 'password':
      return password_(session_(body.token), body);
    case 'logout':
      CacheService.getScriptCache().remove(sessionKey_(body.token));
      return { ok: true };
    default:
      return { ok: false, error: 'Ação desconhecida.' };
  }
}

function login_(body) {
  var cie = String(body.cie || '').replace(/\D/g, '').slice(0, 10).replace(/^0+/, '');
  var password = String(body.password || '').trim().slice(0, 100);
  var id = lookup_(index_().cie, cie);
  if (id !== undefined) {
    attempt_(id, cie);
  }
  var entity = id !== undefined ? entity_(id) : null;
  var usable = !!(entity && entity.hash && entity.salt);
  // CIE que não existe gasta o mesmo tempo, para não revelar quais existem.
  var hash = pbkdf2_(password, usable ? entity.salt : 'nenhum', usable ? entity.iterations : 20000);
  if (!usable || !same_(hash, entity.hash)) {
    throw new Error('CIE ou senha incorretos.');
  }
  attemptOk_(id);
  return open_(entity, entity.name, 'CIE ' + entity.cie);
}

/** Conta a tentativa antes de conferir a senha: pedidos simultâneos não furam o limite. */
function attempt_(id, cie) {
  withLock_(function () {
    var props = PropertiesService.getScriptProperties();
    var now = Date.now();
    var state = JSON.parse(props.getProperty('fail_' + id) || '{"n":0,"t":0}');
    if (now - state.t > LOCK_MINUTES * 60000) {
      state = { n: 0, t: now };
    }
    if (state.n >= MAX_FAILS) {
      throw new Error('Muitas tentativas. Espere ' + LOCK_MINUTES + ' minutos e tente de novo.');
    }
    state.n++;
    state.t = now;
    props.setProperty('fail_' + id, JSON.stringify(state));
    if (state.n === MAX_FAILS) {
      event_('CIE ' + cie + ': ' + MAX_FAILS + ' tentativas de senha seguidas');
    }
  });
}

function attemptOk_(id) {
  PropertiesService.getScriptProperties().deleteProperty('fail_' + id);
}

/**
 * A escola troca a própria senha. Vale na hora aqui e vai para o GLPI no próximo pull, já como hash.
 * Quem entrou com Google já provou quem é; quem entrou com CIE precisa da senha atual.
 */
function password_(session, body) {
  var entity = session.entity;
  var fresh = String(body.password || '').trim();
  if (fresh.length < 8 || fresh.length > 100) {
    throw new Error('A senha nova precisa ter de 8 a 100 caracteres.');
  }
  if (session.via.indexOf('Google ') !== 0) {
    attempt_(entity.id, entity.cie);
    if (!entity.hash || !same_(pbkdf2_(String(body.current || '').trim().slice(0, 100), entity.salt, entity.iterations), entity.hash)) {
      throw new Error('A senha atual está incorreta.');
    }
    attemptOk_(entity.id);
  }
  if (entity.hash && same_(pbkdf2_(fresh, entity.salt, entity.iterations), entity.hash)) {
    throw new Error('A senha nova é igual à atual.');
  }
  var salt = Utilities.getUuid().replace(/-/g, '');
  var hash = pbkdf2_(fresh, salt, entity.iterations);
  withLock_(function () {
    var now = entity_(entity.id);
    if (!now || now.version !== entity.version) {
      throw new Error('O login da escola acabou de mudar. Entre de novo.');
    }
    var change = {
      uuid: Utilities.getUuid().replace(/-/g, ''), entity: now.id, from: now.version,
      version: Utilities.getUuid().replace(/-/g, '').slice(0, 16), salt: salt, hash: hash, by: session.name, via: session.via
    };
    // Primeiro a fila: se algo cair no meio, o GLPI nunca fica sem saber da troca.
    var box = outbox_();
    box.passwords.push(change);
    write_('saida.json', box);
    now.salt = salt;
    now.hash = hash;
    now.version = change.version;
    write_('escola_' + now.id + '.json', now);
  });
  // As outras sessões da escola caem; esta continua com um token novo.
  CacheService.getScriptCache().remove(sessionKey_(body.token));
  return open_(entity_(entity.id), session.name, session.via);
}

function google_(body) {
  var clientId = settings_().client_id;
  if (!clientId) {
    throw new Error('Entrada com Google não configurada.');
  }
  var response = UrlFetchApp.fetch('https://oauth2.googleapis.com/tokeninfo', {
    method: 'post', payload: { id_token: String(body.credential || '').slice(0, 5000) }, muteHttpExceptions: true
  });
  var info = response.getResponseCode() === 200 ? JSON.parse(response.getContentText()) : {};
  if (info.aud !== clientId || String(info.email_verified) !== 'true' || Number(info.exp) * 1000 < Date.now()
    || ['accounts.google.com', 'https://accounts.google.com'].indexOf(info.iss) < 0) {
    throw new Error('Não foi possível confirmar a conta Google.');
  }
  var email = String(info.email || '').toLowerCase();
  var id = lookup_(index_().email, email);
  if (id === undefined) {
    throw new Error('O e-mail ' + email + ' não está liberado para nenhuma escola. Peça à URE.');
  }
  return open_(entity_(id), clean_(info.name || email, 120), 'Google ' + email);
}

/** Abre a sessão: só o hash do token fica guardado. */
function open_(entity, name, via) {
  var token = (Utilities.getUuid() + Utilities.getUuid()).replace(/-/g, '');
  var session = { e: entity.id, v: entity.version, name: name, via: via, t: Date.now() };
  CacheService.getScriptCache().put(sessionKey_(token), JSON.stringify(session), IDLE_SECONDS);
  withLock_(function () { event_(name + ' entrou com ' + (via.indexOf('CIE ') === 0 ? 'o ' : 'a conta ') + via + (name === entity.name ? '' : ' (' + entity.name + ')')); });
  // Último acesso da escola, que só a URE vê.
  PropertiesService.getScriptProperties().setProperty('seen_' + entity.id, String(Date.now()));
  var data = list_({ entity: entity, name: name, via: via });
  data.token = token;
  return data;
}

/** auto: atualização sozinha da página, que não conta como uso. */
function session_(token, auto) {
  var cache = CacheService.getScriptCache();
  var key = sessionKey_(token);
  var session = JSON.parse(cache.get(key) || 'null');
  var entity = session && Date.now() - session.t < SESSION_HOURS * 3600000 ? entity_(session.e) : null;
  if (!entity || entity.version !== session.v) {
    cache.remove(key);
    var error = new Error('Sua sessão terminou. Entre de novo.');
    error.expired = true;
    throw error;
  }
  if (!auto) {
    cache.put(key, JSON.stringify(session), IDLE_SECONDS);
  }
  return { entity: entity, name: session.name, via: session.via };
}

/** Quem está mexendo: a escola ou, se veio a escola escolhida, a URE. */
function member_(body) {
  return body.entity === undefined ? session_(body.token) : adminSchool_(adminSession_(body.token), body);
}

/** Vai junto no que a URE faz pela escola: o GLPI confere se o acesso ainda vale. */
function stamp_(session, row) {
  if (session.admin) {
    row.user = session.admin.id;
    row.version = session.admin.version;
  }
  return row;
}

function sessionKey_(token) {
  return 's_' + digest_(String(token || ''));
}

/** Pedidos ainda não buscados pelo GLPI, junto com os que ele já devolveu. */
function list_(session) {
  var entity = session.entity;
  var known = {};
  entity.requests.forEach(function (r) { known[r.uuid] = true; });
  var waiting = outbox_().changes.filter(function (c) { return c.entity === entity.id && !known[c.uuid]; })
    .map(function (c) {
      return { uuid: c.uuid, id: c.id, name: c.name, status: c.status, reason: c.reason, by: c.by, state: 'sending', note: '', at: c.at };
    });
  outbox_().moves.forEach(function (m) {
    if (m.entity === entity.id && !known[m.uuid]) {
      waiting.push({
        uuid: m.uuid, move: true, ids: m.items.map(function (i) { return i.id; }), items: m.names, status: '', reason: '', person: m.person,
        name: 'Transferência para ' + (m.kind === 'tech' ? 'Assistência Técnica' : 'URE') + ' (' + m.items.length + ')', by: m.by, state: 'sending', note: '', at: m.at
      });
    }
  });
  var numbers = idents_(entity, outbox_());
  entity.machines.forEach(function (m) { m.ident = numbers[m.id] || 0; });
  return {
    ok: true, silent: silent_(), idents: true,
    notices: notices_().filter(function (a) { return a.entity === null || a.entity === entity.id; }).map(function (a) { return { text: a.text, at: a.at }; }), school: entity.name, cie: entity.cie, name: session.name, updated: entity.updated,
    google: session.via.indexOf('Google ') === 0, statuses: settings_().statuses || [],
    need_problems: settings_().need_problems || [], checklists: settings_().problems || {}, machines: entity.machines, requests: waiting.reverse().concat(entity.requests)
  };
}

/** Problemas marcados que existem na checklist de algum dos tipos. */
function problems_(body, machines) {
  var lists = settings_().problems || {};
  var allowed = {};
  machines.forEach(function (m) { (lists[m.type] || []).forEach(function (p) { allowed['p' + p] = true; }); });
  return (Array.isArray(body.problems) ? body.problems : []).map(String).filter(function (p, i, all) {
    return allowed['p' + p] && all.indexOf(p) === i;
  });
}

/** Escola relida dentro da trava: o GLPI pode ter atualizado neste meio-tempo. */
function fresh_(session) {
  var entity = entity_(session.entity.id);
  if (session.admin) {
    if (!entity) {
      throw new Error('O login desta escola foi desativado.');
    }
    return entity;
  }
  if (!entity || entity.version !== session.entity.version) {
    var expired = new Error('Sua sessão terminou. Entre de novo.');
    expired.expired = true;
    throw expired;
  }
  return entity;
}

/** Máquina com mudança ou transferência ainda a caminho do GLPI, ou esperando decisão. */
function busy_(entity, box, id) {
  return box.changes.some(function (c) { return c.entity === entity.id && c.id === id; })
    || box.moves.some(function (m) { return m.entity === entity.id && m.items.some(function (i) { return i.id === id; }); })
    || entity.requests.some(function (r) { return r.state === 'pending' && (r.id === id || (r.ids || []).indexOf(id) >= 0); });
}

/** Números que valem na escola, contando os que ainda estão a caminho do GLPI. */
function idents_(entity, box) {
  var numbers = {};
  entity.machines.forEach(function (m) { numbers[m.id] = m.ident || 0; });
  box.idents.forEach(function (b) {
    if (b.entity === entity.id) {
      b.items.forEach(function (i) { numbers[i.id] = i.number; });
    }
  });
  return numbers;
}

/** Identificação: número que não se repete na escola. Vale tudo ou nada. */
function ident_(session, body) {
  var uuid = String(body.uuid || '');
  var items = Array.isArray(body.items) ? body.items : [];
  if (!/^[a-f0-9]{32}$/.test(uuid)) {
    throw new Error('Pedido inválido.');
  }
  if (!items.length || items.length > MAX_ITEMS) {
    throw new Error('Escolha de 1 a ' + MAX_ITEMS + ' máquinas por vez.');
  }
  return withLock_(function () {
    var entity = fresh_(session);
    var box = outbox_();
    var repeated = box.idents.some(function (b) { return b.uuid === uuid; });
    if (!repeated) {
      var numbers = idents_(entity, box);
      var chosen = {};
      items.forEach(function (item) {
        var id = Number(item && item.id);
        var text = String(item && item.number !== undefined && item.number !== null ? item.number : '').trim();
        if (numbers[id] === undefined || !entity.machines.some(function (m) { return m.id === id; })) {
          throw new Error('Esta máquina não é da sua escola.');
        }
        if (text !== '' && !(/^[0-9]{1,6}$/.test(text) && Number(text) > 0)) {
          throw new Error('Use só números, de 1 a 999999.');
        }
        chosen[id] = text === '' ? 0 : Number(text);
      });
      Object.keys(chosen).forEach(function (id) { numbers[id] = chosen[id]; });
      var seen = {};
      Object.keys(numbers).forEach(function (id) {
        var n = numbers[id];
        // Só reclama do que está sendo mudado agora.
        if (n && seen[n] !== undefined && (chosen[id] !== undefined || chosen[seen[n]] !== undefined)) {
          throw new Error('O número ' + (n < 10 ? '0' + n : n) + ' já está em outra máquina da escola.');
        }
        seen[n] = id;
      });
      if (box.idents.length >= MAX_OUTBOX) {
        throw new Error('Muitas mudanças esperando o GLPI. Tente mais tarde.');
      }
      box.idents.push(stamp_(session, {
        uuid: uuid, entity: entity.id, by: session.name, via: session.via, at: new Date().toISOString(),
        items: Object.keys(chosen).map(function (id) { return { id: Number(id), number: chosen[id] }; })
      }));
      write_('saida.json', box);
    }
    var data = list_({ entity: entity, name: session.name, via: session.via, admin: session.admin });
    data.done = items.length;
    data.problems = [];
    return data;
  });
}

/** Nome completo em maiúsculas. */
function fullName_(value) {
  var name = clean_(value, 120).replace(/\s+/g, ' ').toUpperCase();
  var words = name.split(' ').filter(function (w) { return w.length >= 2; });
  if (words.length < 2 || !/^[A-ZÀ-Ý'.\- ]+$/.test(name)) {
    throw new Error('Informe o nome completo da pessoa, só com letras.');
  }
  return name;
}

/** CPF ou RG (padrão de SP), conferindo o dígito verificador. */
function document_(type, value) {
  var raw = String(value === undefined || value === null ? '' : value).toUpperCase().replace(/[^0-9X]/g, '');
  var i;
  var sum = 0;
  if (type === 'CPF') {
    var ok = /^[0-9]{11}$/.test(raw) && !/^(.)\1{10}$/.test(raw);
    for (var length = 9; ok && length <= 10; length++) {
      for (sum = 0, i = 0; i < length; i++) {
        sum += Number(raw.charAt(i)) * (length + 1 - i);
      }
      ok = (sum * 10 % 11) % 10 === Number(raw.charAt(length));
    }
    if (!ok) {
      throw new Error('CPF inválido. Confira os números.');
    }
    return raw;
  }
  if (type !== 'RG') {
    throw new Error('Escolha CPF ou RG.');
  }
  for (i = 0; i < 8; i++) {
    sum += Number(raw.charAt(i)) * (i + 2);
  }
  var digit = (11 - sum % 11) % 11;
  if (!/^[0-9]{8}[0-9X]$/.test(raw) || /^(.)\1{7}/.test(raw) || raw.charAt(8) !== (digit === 10 ? 'X' : String(digit))) {
    throw new Error('RG inválido. Confira os números ou use o CPF.');
  }
  return raw;
}

/** Transferir para a URE (espera aprovação) ou para a assistência técnica (vale na hora). */
function transfer_(session, body) {
  var kind = String(body.kind || '');
  var uuid = String(body.uuid || '');
  var items = Array.isArray(body.items) ? body.items : [];
  if (['ure', 'tech'].indexOf(kind) < 0) {
    throw new Error('Escolha para onde transferir.');
  }
  if (!/^[a-f0-9]{32}$/.test(uuid)) {
    throw new Error('Pedido inválido.');
  }
  if (!items.length || items.length > MAX_ITEMS) {
    throw new Error('Escolha de 1 a ' + MAX_ITEMS + ' máquinas por vez.');
  }
  var person = fullName_(body.person);
  var type = String(body.doc_type || '');
  var doc = document_(type, body.doc);
  return withLock_(function () {
    var entity = fresh_(session);
    var box = outbox_();
    var answer = function (done, problems) {
      var data = list_({ entity: entity, name: session.name, via: session.via, admin: session.admin });
      data.done = done;
      data.problems = problems;
      return data;
    };
    if (entity.requests.concat(box.moves).some(function (r) { return r.uuid === uuid; })) {
      return answer(items.length, []);
    }
    var problems = [];
    var chosen = [];
    items.forEach(function (item) {
      var id = Number(item && item.id);
      var machine = entity.machines.filter(function (m) { return m.id === id; })[0];
      var problem = !machine ? 'Esta máquina não é da sua escola.'
        : machine.locked ? (machine.where || 'Está em transferência') + '.'
        : machine.status === 'Inservível' ? 'Está Inservível: só a URE pode mudar.'
        : machine.base !== String(item.base || '') ? 'Mudou no GLPI. Confira a lista atualizada e tente de novo.'
        : busy_(entity, box, id) ? 'Já tem uma mudança a caminho.'
        : chosen.some(function (m) { return m.id === id; }) ? 'Repetida.' : '';
      if (problem) {
        problems.push({ id: id, name: machine ? machine.name : '', error: problem });
      } else {
        chosen.push(machine);
      }
    });
    // Tudo ou nada: a transferência é um pacote só.
    if (problems.length) {
      return answer(0, problems);
    }
    if (box.moves.length >= MAX_OUTBOX) {
      throw new Error('Muitas transferências esperando o GLPI. Tente mais tarde.');
    }
    box.moves.push(stamp_(session, {
      uuid: uuid, entity: entity.id, school: entity.name, kind: kind, person: person, doc_type: type, doc: doc, names: chosen.map(function (m) { return m.name; }),
      items: chosen.map(function (m) { return { id: m.id, base: m.base }; }), by: session.name, via: session.via, at: new Date().toISOString()
    }));
    write_('saida.json', box);
    return answer(chosen.length, []);
  });
}

/** Mudança de status: o GLPI aplica na próxima busca. Com back, confirma a volta da assistência. */
function change_(session, body) {
  var status = String(body.status || '');
  var items = Array.isArray(body.items) ? body.items : [];
  var back = body.back === true;
  if ((settings_().statuses || []).indexOf(status) < 0) {
    throw new Error('Escolha um status da lista.');
  }
  if (!items.length || items.length > (back ? 1 : MAX_ITEMS)) {
    throw new Error(back ? 'Confirme um aparelho por vez.' : 'Escolha de 1 a ' + MAX_ITEMS + ' máquinas por vez.');
  }
  var need = (settings_().need_problems || []).indexOf(status) >= 0;
  return withLock_(function () {
    var entity = fresh_(session);
    var box = outbox_();
    var done = [];
    var problems = [];
    items.forEach(function (item) {
      var uuid = String(item && item.uuid || '');
      var id = Number(item && item.id);
      var machine = entity.machines.filter(function (m) { return m.id === id; })[0];
      var has = function (r) { return r.uuid === uuid; };
      var problem = '';
      var list = machine && need ? problems_(body, [machine]) : [];
      if (!/^[a-f0-9]{32}$/.test(uuid)) {
        problem = 'Pedido inválido.';
      } else if (entity.requests.some(has) || box.changes.some(has)) {
        // Mesmo envio repetido (duplo toque, internet caiu): já está guardado.
        done.push(uuid);
        return;
      } else if (!machine) {
        problem = 'Esta máquina não é da sua escola.';
      } else if (back ? machine.move !== 'tech' : machine.locked) {
        problem = back ? 'Não está na assistência técnica.' : (machine.where || 'Está em transferência') + '.';
      } else if (machine.base !== String(item.base || '')) {
        problem = 'Mudou no GLPI. Confira a lista atualizada e tente de novo.';
      } else if (!back && machine.status === 'Inservível' && !(session.admin && body.unlock === true)) {
        problem = 'Está Inservível: só a URE pode mudar.';
      } else if (!back && machine.status === status) {
        problem = 'Já está com este status.';
      } else if (busy_(entity, box, id)) {
        problem = 'Já tem uma mudança a caminho.';
      } else if (need && !list.length) {
        problem = 'Marque pelo menos um problema deste aparelho.';
      } else if (box.changes.length >= MAX_OUTBOX) {
        problem = 'Muitos pedidos esperando o GLPI. Tente mais tarde.';
      }
      if (problem) {
        problems.push({ id: id, name: machine ? machine.name : '', error: problem });
        return;
      }
      var change = {
        uuid: uuid, entity: entity.id, school: entity.name, id: id, name: machine.name, from: machine.status, base: machine.base, status: status,
        problems: list, reason: list.join('; '), back: back,
        by: session.name, via: session.via, at: new Date().toISOString()
      };
      // Só a URE chega aqui com uma Inservível.
      change.unlock = !back && machine.status === 'Inservível';
      box.changes.push(stamp_(session, change));
      done.push(uuid);
    });
    if (done.length) {
      write_('saida.json', box);
    }
    var data = list_({ entity: entity, name: session.name, via: session.via, admin: session.admin });
    data.done = done.length;
    data.problems = problems;
    return data;
  });
}

// ---------------------------------------------------------------- URE

function admin_() {
  return read_('admin.json') || { admins: [], requests: [] };
}

function adminLogin_(body) {
  var login = clean_(body.login, 255).toLowerCase();
  var admin = admin_().admins.filter(function (a) { return a.login === login; })[0];
  if (admin) {
    attempt_('adm_' + admin.id, 'da URE ' + login);
  }
  var hash = pbkdf2_(String(body.password || '').trim().slice(0, 100), admin ? admin.salt : 'nenhum', admin ? admin.iterations : 20000);
  if (!admin || !same_(hash, admin.hash)) {
    throw new Error('Usuário ou senha incorretos.');
  }
  attemptOk_('adm_' + admin.id);
  var token = (Utilities.getUuid() + Utilities.getUuid()).replace(/-/g, '');
  CacheService.getScriptCache().put(sessionKey_(token), JSON.stringify({ a: admin.id, v: admin.version, t: Date.now() }), IDLE_SECONDS);
  withLock_(function () { event_('Administrador ' + login + ' entrou na página'); });
  var data = adminList_(admin);
  data.token = token;
  return data;
}

function adminSession_(token, auto) {
  var cache = CacheService.getScriptCache();
  var key = sessionKey_(token);
  var session = JSON.parse(cache.get(key) || 'null');
  var admin = session && session.a && Date.now() - session.t < SESSION_HOURS * 3600000
    ? admin_().admins.filter(function (a) { return a.id === session.a && a.version === session.v; })[0] : null;
  if (!admin) {
    var error = new Error('Sua sessão terminou. Entre de novo.');
    error.expired = true;
    throw error;
  }
  if (!auto) {
    cache.put(key, JSON.stringify(session), IDLE_SECONDS);
  }
  return admin;
}

function adminList_(admin) {
  var sent = {};
  var box = outbox_();
  var known = {};
  var requests = admin_().requests;
  var undoing = {};
  box.decisions.forEach(function (d) {
    if (d.undo) {
      undoing[d.request] = true;
    } else {
      sent[d.request] = d.approve;
    }
  });
  requests.forEach(function (r) { known[r.uuid] = true; });
  // Acabou de ser pedido: aparece já, mas só dá para decidir depois que o GLPI conferir.
  var arriving = box.moves.filter(function (m) { return m.kind === 'ure' && !known[m.uuid]; }).map(function (m) {
    return {
      uuid: m.uuid, number: 0, move: true, kind: m.kind, school: m.school, name: 'Transferir ' + m.items.length + ' para URE', items: m.names,
      reason: '', person: m.person, by: m.by, via: m.via, state: 'arriving', note: '', at: m.at
    };
  });
  return {
    ok: true, silent: silent_(), notices: notices_(), seen: seen_(), admin: true, stats: admin_().stats || null, name: admin.name || admin.login,
    requests: arriving.reverse().concat(requests.map(function (r) {
      if (r.state === 'pending' && sent[r.uuid] !== undefined) {
        r.state = sent[r.uuid] ? 'approving' : 'rejecting';
      }
      if (undoing[r.uuid]) {
        r.state = 'undoing';
        r.undo = false;
      }
      return r;
    }))
  };
}

/** Pede para desfazer: o GLPI confere se nada mudou depois e aplica no nome de quem pediu. */
function adminUndo_(admin, body) {
  var uuid = String(body.request || '');
  return withLock_(function () {
    var box = outbox_();
    var row = admin_().requests.filter(function (r) { return r.uuid === uuid && r.undo === true; })[0];
    if (!row) {
      throw new Error('Esta mudança não pode mais ser desfeita.');
    }
    if (!box.decisions.some(function (d) { return d.request === uuid; })) {
      box.decisions.push({ uuid: Utilities.getUuid().replace(/-/g, ''), request: uuid, undo: true, approve: false, note: '', user: admin.id, version: admin.version });
      write_('saida.json', box);
    }
    return adminList_(admin);
  });
}

/** Escola escolhida pela URE: só as que estão no painel. */
function adminSchool_(admin, body) {
  var id = Number(body.entity);
  var known = ((admin_().stats || {}).schools || []).some(function (s) { return s.id === id; });
  var entity = known ? entity_(id) : null;
  if (!entity) {
    throw new Error('Esta escola ainda não chegou do GLPI. Tente em alguns minutos.');
  }
  return { entity: entity, name: admin.name || admin.login, via: 'URE', admin: admin };
}

/** O que a busca precisa de cada escola, guardado por 6 horas e renovado quando o GLPI envia a escola. */
function searchRows_(id) {
  return withLock_(function () {
    var entity = entity_(id);
    return entity ? searchStore_(entity) : [];
  });
}

function searchStore_(entity) {
  var rows = entity.machines.map(function (m) {
    return [m.id, m.name || '', m.serial || '', m.control || '', m.ident || 0, m.maker || '', m.category || m.type || '', m.status, m.where || ''];
  });
  try {
    CacheService.getScriptCache().put('busca_' + entity.id, JSON.stringify(rows), 21600);
  } catch (error) {
    // Escola grande demais para a memória: a busca lê do Drive, e a cópia velha não pode ficar.
    CacheService.getScriptCache().remove('busca_' + entity.id);
  }
  return rows;
}

function plain_(value) {
  return String(value).toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
}

/** Procura uma máquina em todas as escolas do painel. */
function adminSearch_(admin, body) {
  var words = plain_(clean_(body.q, 100)).split(/\s+/).filter(Boolean);
  if (words.join('').length < 3) {
    throw new Error('Digite pelo menos 3 letras ou números.');
  }
  var schools = (admin_().stats || {}).schools || [];
  var saved = CacheService.getScriptCache().getAll(schools.map(function (s) { return 'busca_' + s.id; }));
  var found = [];
  schools.forEach(function (s) {
    var rows = saved['busca_' + s.id] ? JSON.parse(saved['busca_' + s.id]) : searchRows_(s.id);
    rows.forEach(function (m) {
      var text = plain_([m[1], m[2], m[3], m[5], m[6]].join(' '));
      if (words.every(function (w) { return text.indexOf(w) >= 0; })) {
        found.push({ entity: s.id, school: s.name, id: m[0], name: m[1], serial: m[2], ident: m[4], category: m[6], status: m[7], where: m[8], exact: plain_(m[2]) === words[0] });
      }
    });
  });
  found.sort(function (a, b) { return Number(b.exact) - Number(a.exact); });
  return { ok: true, total: found.length, rows: found.slice(0, 60) };
}

/** Histórico de uma máquina: só para a URE. */
function adminHistory_(admin, body) {
  var entity = adminSchool_(admin, body).entity;
  var id = Number(body.id);
  if (!entity.machines.some(function (m) { return m.id === id; })) {
    throw new Error('Esta máquina não está mais nesta escola.');
  }
  return { ok: true, rows: (read_('hist_' + entity.id + '.json') || {})[id] || [] };
}

/** Quando cada escola entrou por último. "since": desde quando isso é anotado. */
function seen_() {
  var props = PropertiesService.getScriptProperties();
  var all = props.getProperties();
  if (!all.SEEN_SINCE) {
    all.SEEN_SINCE = String(Date.now());
    props.setProperty('SEEN_SINCE', all.SEEN_SINCE);
  }
  var schools = {};
  Object.keys(all).forEach(function (key) {
    if (key.indexOf('seen_') === 0) {
      schools[key.slice(5)] = new Date(Number(all[key])).toISOString();
    }
  });
  return { since: new Date(Number(all.SEEN_SINCE)).toISOString(), schools: schools };
}

/** Avisos da URE que ainda valem. */
function notices_() {
  var cache = CacheService.getScriptCache();
  var saved = cache.get('avisos');
  var list = saved ? JSON.parse(saved) : read_('avisos.json') || [];
  if (!saved) {
    cache.put('avisos', JSON.stringify(list), 300);
  }
  return list.filter(function (a) { return !a.until || Date.parse(a.until) > Date.now(); });
}

function saveNotices_(list) {
  write_('avisos.json', list);
  CacheService.getScriptCache().remove('avisos');
}

/** Recado para todas as escolas (entity null) ou para uma só. */
function adminNotice_(admin, body) {
  var text = clean_(body.text, 500);
  var days = Number(body.days);
  var uuid = String(body.uuid || '');
  if (!text) {
    throw new Error('Escreva o aviso.');
  }
  if ([0, 1, 7, 30].indexOf(days) < 0 || !/^[a-f0-9]{32}$/.test(uuid)) {
    throw new Error('Pedido inválido.');
  }
  var entity = null;
  var school = 'Todas as escolas';
  if (body.entity !== null && body.entity !== undefined) {
    var chosen = ((admin_().stats || {}).schools || []).filter(function (s) { return s.id === body.entity; })[0];
    if (!chosen) {
      throw new Error('Escolha uma escola da lista.');
    }
    entity = chosen.id;
    school = chosen.name;
  }
  return withLock_(function () {
    var list = notices_();
    if (!list.some(function (a) { return a.uuid === uuid; })) {
      if (list.length >= 20) {
        throw new Error('Já são 20 avisos. Remova algum antes.');
      }
      var by = admin.name || admin.login;
      list.unshift({ uuid: uuid, entity: entity, school: school, text: text, by: by, at: new Date().toISOString(),
        until: days ? new Date(Date.now() + days * 86400000).toISOString() : '' });
      saveNotices_(list);
      event_(by + ' publicou um aviso para ' + school + ': ' + text);
    }
    return adminList_(admin);
  });
}

function adminNoticeRemove_(admin, body) {
  var uuid = String(body.uuid || '');
  return withLock_(function () {
    var list = notices_();
    var gone = list.filter(function (a) { return a.uuid === uuid; })[0];
    if (gone) {
      saveNotices_(list.filter(function (a) { return a !== gone; }));
      event_((admin.name || admin.login) + ' removeu o aviso para ' + gone.school + ': ' + gone.text);
    }
    return adminList_(admin);
  });
}

/** Minutos desde a última vez que o GLPI buscou os pedidos. */
function silent_() {
  var last = Number(PropertiesService.getScriptProperties().getProperty('LAST_PULL') || 0);
  return last ? Math.floor((Date.now() - last) / 60000) : 0;
}

/** Só registra a decisão: quem confere a permissão e aplica é o GLPI. */
function adminDecide_(admin, body) {
  var note = clean_(body.note, 300);
  var approve = body.approve === true;
  var uuids = Array.isArray(body.requests) ? body.requests.map(String) : [];
  if (!uuids.length || uuids.length > MAX_ITEMS) {
    throw new Error('Escolha de 1 a ' + MAX_ITEMS + ' pedidos por vez.');
  }
  if (!approve && !note) {
    throw new Error('Escreva o motivo da recusa: a escola vai ver.');
  }
  return withLock_(function () {
    var box = outbox_();
    var open = {};
    admin_().requests.forEach(function (r) { open[r.uuid] = r.state === 'pending'; });
    box.decisions.forEach(function (d) { open[d.request] = false; });
    var done = 0;
    uuids.forEach(function (uuid) {
      if (open[uuid] !== true) {
        return;
      }
      open[uuid] = false;
      done++;
      box.decisions.push({ uuid: Utilities.getUuid().replace(/-/g, ''), request: uuid, approve: approve, note: note, user: admin.id, version: admin.version });
    });
    if (done) {
      write_('saida.json', box);
    }
    var data = adminList_(admin);
    data.done = done;
    data.skipped = uuids.length - done;
    return data;
  });
}

// ---------------------------------------------------------------- GLPI

function glpi_(body) {
  if (!secretOk_(body.secret)) {
    return { ok: false, error: 'Segredo inválido.' };
  }
  switch (body.action) {
    case 'ping':
      folder_();
      return { ok: true };
    case 'pull':
      return pull_(body.settings);
    case 'push':
      return withLock_(function () { return push_(body.entity); });
    case 'push_admin':
      return withLock_(function () {
        write_('admin.json', { admins: body.data.admins || [], requests: body.data.requests || [], stats: body.data.stats || null });
        return { ok: true };
      });
    case 'ack':
      return withLock_(function () { return ack_(body.uuids); });
    default:
      return { ok: false, error: 'Ação desconhecida.' };
  }
}

function pull_(settings) {
  var value = JSON.stringify({
    statuses: settings && settings.statuses || [], need_problems: settings && settings.need_problems || [],
    problems: settings && settings.problems || {}, client_id: String(settings && settings.client_id || '')
  });
  var props = PropertiesService.getScriptProperties();
  props.setProperty('LAST_PULL', String(Date.now()));
  var digest = digest_(value);
  if (props.getProperty('SETTINGS_SHA') !== digest || !file_('config.json')) {
    withLock_(function () { write_('config.json', JSON.parse(value)); });
    props.setProperty('SETTINGS_SHA', digest);
    CacheService.getScriptCache().remove('config');
  }
  var box = outbox_();
  return { ok: true, changes: box.changes.slice(0, 100), moves: box.moves.slice(0, 50), idents: box.idents.slice(0, 50), events: box.events.slice(0, 100), passwords: box.passwords, decisions: box.decisions.slice(0, 100), empty: !Object.keys(index_().cie).length || props.getProperty('FORMAT') !== FORMAT };
}

function push_(entity) {
  var id = Number(entity && entity.id);
  if (!entity || !(id >= 0)) {
    throw new Error('Escola inválida.');
  }
  var index = index_();
  ['cie', 'email'].forEach(function (group) {
    Object.keys(index[group]).forEach(function (key) {
      if (index[group][key] === id) {
        delete index[group][key];
      }
    });
  });
  if (entity.active) {
    // Troca de senha que o GLPI ainda não buscou: continua valendo, a não ser que a URE tenha mudado o login.
    outbox_().passwords.forEach(function (p) {
      if (p.entity === id && p.from === entity.version) {
        entity.salt = p.salt;
        entity.hash = p.hash;
        entity.version = p.version;
      }
    });
    // Em arquivo separado, e só quando muda: a lista da escola continua leve.
    var history = entity.history || {};
    var digest = digest_(JSON.stringify(history));
    delete entity.history;
    if (PropertiesService.getScriptProperties().getProperty('HIST_' + id) !== digest) {
      write_('hist_' + id + '.json', history);
      PropertiesService.getScriptProperties().setProperty('HIST_' + id, digest);
    }
    entity.updated = new Date().toISOString();
    write_('escola_' + id + '.json', entity);
    searchStore_(entity);
    // Sem os zeros da frente: 049700 e 49700 entram na mesma escola.
    index.cie[String(entity.cie).replace(/^0+/, '')] = id;
    (entity.emails || []).forEach(function (email) { index.email[String(email).toLowerCase()] = id; });
  } else {
    write_('escola_' + id + '.json', null);
    write_('hist_' + id + '.json', null);
    PropertiesService.getScriptProperties().deleteProperty('HIST_' + id);
    CacheService.getScriptCache().remove('busca_' + id);
  }
  write_('indice.json', index);
  PropertiesService.getScriptProperties().setProperty('FORMAT', FORMAT);
  return { ok: true };
}

function ack_(uuids) {
  var done = {};
  (Array.isArray(uuids) ? uuids : []).forEach(function (uuid) { done[uuid] = true; });
  var box = outbox_();
  var keep = function (row) { return !done[row.uuid]; };
  write_('saida.json', { changes: box.changes.filter(keep), moves: box.moves.filter(keep), idents: box.idents.filter(keep), events: box.events.filter(keep), passwords: box.passwords.filter(keep), decisions: box.decisions.filter(keep) });
  return { ok: true };
}

// ---------------------------------------------------------------- dados

function settings_() {
  var cache = CacheService.getScriptCache();
  var saved = cache.get('config');
  if (saved) {
    return JSON.parse(saved);
  }
  var value = read_('config.json') || {};
  cache.put('config', JSON.stringify(value), 300);
  return value;
}

function index_() {
  return read_('indice.json') || { cie: {}, email: {} };
}

function lookup_(group, key) {
  return Object.prototype.hasOwnProperty.call(group, key) ? group[key] : undefined;
}

function entity_(id) {
  var entity = read_('escola_' + Number(id) + '.json');
  return entity && entity.active ? entity : null;
}

function outbox_() {
  var box = read_('saida.json') || {};
  return { changes: box.changes || [], moves: box.moves || [], idents: box.idents || [], events: box.events || [], passwords: box.passwords || [], decisions: box.decisions || [] };
}

/** Para o log do GLPI. Chamar sempre dentro de withLock_. */
function event_(text) {
  var box = outbox_();
  box.events.push({ uuid: Utilities.getUuid().replace(/-/g, ''), text: clean_(text, 300) });
  box.events = box.events.slice(-MAX_EVENTS);
  write_('saida.json', box);
}

/** O id de cada arquivo fica nas propriedades: procurar por nome no Drive é lento e atrasa a aparecer. */
function file_(name) {
  var id = PropertiesService.getScriptProperties().getProperty('file_' + name);
  if (!id) {
    return null;
  }
  try {
    var file = DriveApp.getFileById(id);
    return file.isTrashed() ? null : file;
  } catch (error) {
    // Só recria se a pasta estiver acessível: queda do Drive não pode virar fila vazia.
    if (folder_().getFilesByName(name).hasNext()) {
      throw error;
    }
    return null;
  }
}

function read_(name) {
  var file = file_(name);
  return file ? JSON.parse(file.getBlob().getDataAsString('UTF-8')) : null;
}

function write_(name, value) {
  var content = JSON.stringify(value);
  var file = file_(name);
  if (file) {
    file.setContent(content);
  } else {
    file = folder_().createFile(name, content, 'text/plain');
    PropertiesService.getScriptProperties().setProperty('file_' + name, file.getId());
  }
}

function folder_() {
  var id = PropertiesService.getScriptProperties().getProperty('FOLDER_ID');
  if (!id) {
    throw new Error('Rode a função configurar() no editor do Apps Script.');
  }
  return DriveApp.getFolderById(id);
}

function withLock_(callback) {
  var lock = LockService.getScriptLock();
  if (!lock.tryLock(20000)) {
    throw new Error('A página está ocupada. Tente de novo em instantes.');
  }
  try {
    return callback();
  } finally {
    lock.releaseLock();
  }
}

// ---------------------------------------------------------------- apoio

function clean_(value, max) {
  return String(value === undefined || value === null ? '' : value).replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/g, '').trim().slice(0, max);
}

function secretOk_(secret) {
  var expected = PropertiesService.getScriptProperties().getProperty('SECRET');
  return !!expected && same_(digest_(String(secret || '')), digest_(expected));
}

function digest_(value) {
  return Utilities.base64EncodeWebSafe(Utilities.computeDigest(Utilities.DigestAlgorithm.SHA_256, value, Utilities.Charset.UTF_8));
}

function same_(a, b) {
  a = String(a);
  b = String(b);
  var diff = a.length ^ b.length;
  for (var i = 0; i < a.length && i < b.length; i++) {
    diff |= a.charCodeAt(i) ^ b.charCodeAt(i);
  }
  return diff === 0;
}

function failure_(error) {
  var known = error instanceof Error && error.message;
  return { ok: false, error: known ? error.message : 'Algo deu errado. Tente de novo.', expired: !!(error && error.expired) };
}

function json_(value) {
  return ContentService.createTextOutput(JSON.stringify(value)).setMimeType(ContentService.MimeType.JSON);
}

/** PBKDF2-HMAC-SHA256 (32 bytes, em hexadecimal), igual ao hash_pbkdf2 do PHP. O Apps Script não traz um. */
function pbkdf2_(password, salt, iterations) {
  var key = utf8_(password);
  if (key.length > 64) {
    key = bytes_(sha256_(iv_(), key, 0));
  }
  while (key.length < 64) {
    key.push(0);
  }
  var inner = sha256Block_(iv_(), words_(key.map(function (b) { return b ^ 0x36; })));
  var outer = sha256Block_(iv_(), words_(key.map(function (b) { return b ^ 0x5c; })));
  var u = hmacEnd_(outer, sha256_(inner, utf8_(salt).concat([0, 0, 0, 1]), 64));
  var t = u.slice();
  for (var i = 1; i < iterations; i++) {
    u = hmacEnd_(outer, hmacEnd_(inner, u));
    for (var j = 0; j < 8; j++) {
      t[j] ^= u[j];
    }
  }
  return bytes_(t).map(function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
}

/** Fecha um hash cujo primeiro bloco já foi processado e que recebe mais 32 bytes. */
function hmacEnd_(state, words) {
  return sha256Block_(state, words.concat([0x80000000, 0, 0, 0, 0, 0, 0, 768]));
}

function iv_() {
  return [0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19];
}

/** SHA-256 dos bytes a partir de um estado; before = bytes já processados. */
function sha256_(state, data, before) {
  var bits = (before + data.length) * 8;
  var padded = data.concat([0x80]);
  while (padded.length % 64 !== 56) {
    padded.push(0);
  }
  padded = padded.concat([0, 0, 0, 0, bits >>> 24 & 255, bits >>> 16 & 255, bits >>> 8 & 255, bits & 255]);
  for (var i = 0; i < padded.length; i += 64) {
    state = sha256Block_(state, words_(padded.slice(i, i + 64)));
  }
  return state;
}

var K_ = [
  0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5, 0xd807aa98, 0x12835b01, 0x243185be,
  0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174, 0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa,
  0x5cb0a9dc, 0x76f988da, 0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967, 0x27b70a85,
  0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85, 0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3,
  0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070, 0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f,
  0x682e6ff3, 0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
];
var W_ = new Int32Array(64);

function sha256Block_(state, words) {
  var a = state[0], b = state[1], c = state[2], d = state[3], e = state[4], f = state[5], g = state[6], h = state[7];
  for (var i = 0; i < 64; i++) {
    if (i < 16) {
      W_[i] = words[i];
    } else {
      var x = W_[i - 15], y = W_[i - 2];
      W_[i] = W_[i - 16] + W_[i - 7] + ((x >>> 7 | x << 25) ^ (x >>> 18 | x << 14) ^ x >>> 3)
        + ((y >>> 17 | y << 15) ^ (y >>> 19 | y << 13) ^ y >>> 10);
    }
    var t1 = h + ((e >>> 6 | e << 26) ^ (e >>> 11 | e << 21) ^ (e >>> 25 | e << 7)) + (e & f ^ ~e & g) + K_[i] + W_[i] | 0;
    var t2 = ((a >>> 2 | a << 30) ^ (a >>> 13 | a << 19) ^ (a >>> 22 | a << 10)) + (a & b ^ a & c ^ b & c) | 0;
    h = g; g = f; f = e; e = d + t1 | 0; d = c; c = b; b = a; a = t1 + t2 | 0;
  }
  return [state[0] + a | 0, state[1] + b | 0, state[2] + c | 0, state[3] + d | 0,
    state[4] + e | 0, state[5] + f | 0, state[6] + g | 0, state[7] + h | 0];
}

function words_(data) {
  var words = [];
  for (var i = 0; i < data.length; i += 4) {
    words.push(data[i] << 24 | data[i + 1] << 16 | data[i + 2] << 8 | data[i + 3]);
  }
  return words;
}

function bytes_(words) {
  var data = [];
  words.forEach(function (w) { data.push(w >>> 24 & 255, w >>> 16 & 255, w >>> 8 & 255, w & 255); });
  return data;
}

function utf8_(text) {
  return unescape(encodeURIComponent(text)).split('').map(function (c) { return c.charCodeAt(0); });
}
