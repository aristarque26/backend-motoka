// node --test tests/smtp.integration.cjs
// A loopback-only SMTP receiver. No messages or codes are printed or written to disk.
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {createServer} = require('node:net');
const {once} = require('node:events');
const {spawn} = require('node:child_process');
const {resolve} = require('node:path');

test('SMTP local : création agence, récupération équipe et voyageur', async t => {
  const messages = [];
  const sockets = new Set();
  const server = createServer(socket => {
    sockets.add(socket);
    socket.on('close',()=>sockets.delete(socket));
    socket.setEncoding('utf8');
    let buffer = '', data = false, body = '', recipient = '';
    const reply = line => socket.write(line+'\r\n');
    reply('220 localhost ESMTP');
    socket.on('data',chunk=>{
      buffer += chunk;
      while (buffer.includes('\r\n')) {
        const end = buffer.indexOf('\r\n');
        const line = buffer.slice(0,end);
        buffer = buffer.slice(end+2);
        if (data) {
          if (line !== '.') { body += line+'\r\n'; continue; }
          messages.push({recipient,body});
          data = false;
          body = '';
          recipient = '';
          reply('250 Accepted');
        } else if (/^(EHLO|HELO|MAIL FROM:|RSET|NOOP)/i.test(line)) reply('250 localhost');
        else if (/^RCPT TO:/i.test(line)) {
          recipient = line.match(/<([^>]+)>/)?.[1];
          reply('250 OK');
        } else if (line === 'DATA') { data=true; reply('354 Continue'); }
        else if (line === 'QUIT') socket.end('221 Bye\r\n');
        else reply('502 Unsupported');
      }
    });
  });
  server.listen(0,'127.0.0.1');
  await once(server,'listening');
  t.after(()=>{for (const socket of sockets) socket.destroy(); server.close();});
  const cwd = resolve(__dirname,'..');
  const child = spawn('php',[],{cwd,timeout:90000,env:{...process.env,
    APP_ENV:'testing',APP_DEBUG:'false',APP_CONFIG_CACHE:resolve(cwd,'bootstrap/cache/smtp-test-'+process.pid+'.php'),
    DB_CONNECTION:'sqlite',DB_DATABASE:':memory:',DB_URL:'',CACHE_STORE:'array',SESSION_DRIVER:'array',
    LOG_CHANNEL:'null',QUEUE_CONNECTION:'sync',BCRYPT_ROUNDS:'4',MAIL_MAILER:'smtp',MAIL_HOST:'127.0.0.1',
    MAIL_PORT:String(server.address().port),MAIL_SCHEME:'smtp',MAIL_URL:'',MAIL_USERNAME:'',MAIL_PASSWORD:'',
    MAIL_FROM_ADDRESS:'motoka@example.org',MAIL_REQUIRE_TLS:'false',MAIL_TIMEOUT:'5'
  }});
  child.stdout.resume();
  child.stderr.resume();
  const ended = once(child,'close');
  child.stdin.end(String.raw`<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$console = $app->make(Illuminate\Contracts\Console\Kernel::class);
$console->bootstrap();
if (!$app->environment('testing') || DB::connection()->getDriverName() !== 'sqlite'
    || DB::connection()->getDatabaseName() !== ':memory:' || config('mail.default') !== 'smtp'
    || config('mail.mailers.smtp.host') !== '127.0.0.1' || config('mail.mailers.smtp.url')) exit(11);
if ($console->call('migrate') !== 0) exit(12);
(new Database\Seeders\AbonnementSeeder)->run();
App\Models\User::factory()->create(['role_enum'=>'superAdmin','email'=>'team@example.org']);
App\Models\Traveller::create(['nom'=>'Test','email'=>'guest@example.org','telephone'=>'0991234567','password'=>Hash::make('test')]);
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);
foreach ([
    ['/api/register-agence/code',['admin_email'=>'owner@example.org'],200],
    ['/api/mot-de-passe/code',['espace'=>'professionnel','email'=>'team@example.org'],202],
    ['/api/mot-de-passe/code',['espace'=>'voyageur','email'=>'guest@example.org'],202],
    ['/api/mot-de-passe/code',['espace'=>'voyageur','email'=>'unknown@example.org'],202],
] as $index => [$path,$input,$status]) {
    $request = Illuminate\Http\Request::create($path,'POST',$input,[],[],['HTTP_ACCEPT'=>'application/json']);
    $response = $http->handle($request);
    if ($response->getStatusCode() !== $status || isset(json_decode($response->getContent(),true)['code'])) exit(20+$index);
    $http->terminate($request,$response);
}
`);
  const [status] = await ended;
  assert.equal(status,0,'Échec de l’initialisation ou de la requête Laravel, étape '+status);
  assert.deepEqual(messages.map(m=>m.recipient),['owner@example.org','team@example.org','guest@example.org']);
  for (const [index,message] of messages.entries()) {
    const body = message.body.split('\r\n\r\n').slice(1).join('').replace(/=\r\n/g,'');
    assert.ok(/code Motoka est \d{6}\b/.test(body));
    assert.ok(body.includes('10 minutes'));
    if(index) assert.ok(body.includes(index===1?'professionnel':'voyageur'));
  }
});
