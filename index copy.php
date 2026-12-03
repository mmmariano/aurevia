<?php
/* =========================================================
   DIAGNÓSTICO GRATUITO
   Recebe o POST do formulário desta própria página (sem arquivo
   separado) e grava cada contato em  /data/diagnosticos.json
   ========================================================= */
const DG_NOTIFY_EMAIL = '';   // opcional: e-mail que recebe um aviso a cada contato. Ex.: 'contato@movitekprojetos.com.br'
const DG_MAX_POR_HORA = 5;    // limite de envios por IP em 1 hora (anti-spam)
const DG_ARQUIVO      = 'diagnosticos.json';

function dg_resp($ok, $msg, $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => $ok, 'msg' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function dg_limpa($s, $max)
{
    $s = (string) $s;
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    return mb_substr($s, 0, $max, 'UTF-8');
}

function dg_receber_contato()
{
    date_default_timezone_set('America/Sao_Paulo');

    /* Honeypot: robôs preenchem, pessoas não. Responde "ok" para não dar pista. */
    if (!empty($_POST['site'])) {
        dg_resp(true, 'Recebemos seu pedido!');
    }

    $nome    = dg_limpa($_POST['nome'] ?? '', 120);
    $empresa = dg_limpa($_POST['empresa'] ?? '', 140);
    $whats   = dg_limpa($_POST['whatsapp'] ?? '', 20);
    $digitos = preg_replace('/\D+/', '', $whats) ?? '';
    $lgpd    = ($_POST['lgpd'] ?? '') === '1';
    $lgpdVer = dg_limpa($_POST['lgpd_versao'] ?? '', 40);
    $origem  = dg_limpa($_POST['origem'] ?? 'home', 60);

    if (mb_strlen($nome, 'UTF-8') < 2)    dg_resp(false, 'Informe seu nome.', 422);
    if (mb_strlen($empresa, 'UTF-8') < 2) dg_resp(false, 'Informe o nome da empresa.', 422);
    if (strlen($digitos) < 10 || strlen($digitos) > 11) dg_resp(false, 'Informe um WhatsApp válido com DDD.', 422);
    if (!$lgpd) dg_resp(false, 'É necessário concordar com o contato e o tratamento dos dados.', 422);

    /* IP e navegador (registro de consentimento LGPD) */
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP)) {
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP'];
    }
    $ua = dg_limpa($_SERVER['HTTP_USER_AGENT'] ?? '', 255);

    /* Pasta de dados protegida */
    $dir = __DIR__ . '/data';
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
        dg_resp(false, 'Não foi possível salvar agora. Tente novamente em instantes.', 500);
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    $arquivo = $dir . '/' . DG_ARQUIVO;

    /* Leitura + gravação com trava (evita perder contatos em envios simultâneos) */
    $fp = @fopen($arquivo, 'c+');
    if (!$fp) {
        dg_resp(false, 'Não foi possível salvar agora. Tente novamente em instantes.', 500);
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        dg_resp(false, 'Não foi possível salvar agora. Tente novamente em instantes.', 500);
    }

    $raw   = stream_get_contents($fp);
    $lista = ($raw !== false && trim($raw) !== '') ? json_decode($raw, true) : [];
    if (!is_array($lista)) {
        /* Arquivo corrompido: guarda uma cópia antes de recomeçar a lista */
        @copy($arquivo, $arquivo . '.corrompido-' . date('Ymd-His'));
        $lista = [];
    }

    $agora = time();
    $contaIp = 0;
    $duplicado = false;
    foreach ($lista as $r) {
        if (!is_array($r)) continue;
        $t = isset($r['data']) ? (int) strtotime((string) $r['data']) : 0;
        if (($r['ip'] ?? '') === $ip && $t > $agora - 3600) $contaIp++;
        if (($r['whatsapp_digitos'] ?? '') === $digitos && $t > $agora - 600) $duplicado = true;
    }

    if ($contaIp >= DG_MAX_POR_HORA) {
        flock($fp, LOCK_UN);
        fclose($fp);
        dg_resp(false, 'Muitas tentativas. Tente novamente mais tarde ou chame no WhatsApp.', 429);
    }
    if ($duplicado) {
        flock($fp, LOCK_UN);
        fclose($fp);
        dg_resp(true, 'Recebemos seu pedido! Nossa equipe entrará em contato em breve.');
    }

    $lista[] = [
        'id'                 => bin2hex(random_bytes(6)),
        'data'               => date('c'),
        'nome'               => $nome,
        'empresa'            => $empresa,
        'whatsapp'           => $whats,
        'whatsapp_digitos'   => $digitos,
        'whatsapp_link'      => 'https://wa.me/55' . $digitos,
        'origem'             => $origem,
        'lgpd_consentimento' => true,
        'lgpd_versao'        => $lgpdVer,
        'ip'                 => $ip,
        'user_agent'         => $ua,
        'status'             => 'novo',
    ];

    $json = json_encode($lista, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) {
        flock($fp, LOCK_UN);
        fclose($fp);
        dg_resp(false, 'Não foi possível salvar agora. Tente novamente em instantes.', 500);
    }

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, $json);
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    /* Aviso opcional por e-mail */
    if (DG_NOTIFY_EMAIL !== '') {
        $assunto = 'Novo pedido de diagnóstico gratuito - ' . $empresa;
        $corpo   = "Novo contato pelo site (diagnóstico gratuito)\n\n"
                 . "Nome: $nome\nEmpresa: $empresa\nWhatsApp: $whats\n"
                 . "Link: https://wa.me/55$digitos\nData: " . date('d/m/Y H:i') . "\n";
        @mail(
            DG_NOTIFY_EMAIL,
            '=?UTF-8?B?' . base64_encode($assunto) . '?=',
            $corpo,
            "Content-Type: text/plain; charset=UTF-8\r\nMIME-Version: 1.0"
        );
    }

    dg_resp(true, 'Recebemos seu pedido! Nossa equipe entrará em contato em breve.');
}

/* Só age quando o POST vem do formulário de diagnóstico; qualquer outra visita segue normal */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['acao'] ?? '') === 'diagnostico') {
    dg_receber_contato();
    exit;
}

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/functions.php';
$page_title = 'Manutenção Industrial e Automação para todo o Brasil | Movitek';
$page_desc = 'Automação industrial, refrigeração, retrofit e manutenção elétrica/mecânica. A Movitek atende indústrias em todo o Brasil. Orçamento via WhatsApp!';
$page_canonical = $cfg['url'] . '/';
$active = 'inicio';

// LGPD: URL da Política de Privacidade (crie esta página ou ajuste o caminho)
$privacidade_url = '/privacidade.php';
// LGPD: versão do texto de consentimento (mude ao alterar o texto, para registrar qual versão o usuário aceitou)
$lgpd_versao = '2026-10-v1';

// Logos dos parceiros (arquivos dentro de /img/)
$logos_parceiros = [
    ['Bauducco',     'logo-bauducco-cliente-movitek.webp'],
    ['Frooty',       'logo-frooty-cliente-movitek.webp'],
    ['ID Logistics', 'logo-id-logistics-cliente-movitek.webp'],
    ['Liv Up',       'logo-liv-up-cliente-movitek.webp'],
];

// Telefone visível no topo (ao lado do botão do WhatsApp).
// Deixe vazio para puxar automaticamente o número de zap() / $cfg, ou preencha ex.: '(35) 3435-0000'
$telefone_topo = '';

$hero_tel_txt  = '';
$hero_tel_href = '';
if ($telefone_topo !== '') {
    $hero_tel_txt = $telefone_topo;
    $d = preg_replace('/\D+/', '', $telefone_topo) ?? '';
    if ($d !== '') {
        $hero_tel_href = 'tel:' . (strpos($d, '0800') === 0 || strpos($d, '400') === 0 ? $d : '+' . (strpos($d, '55') === 0 && strlen($d) >= 12 ? $d : '55' . $d));
    }
} else {
    $d = '';
    if (preg_match('/(?:wa\.me\/|phone=)(\d{10,13})/', (string) zap(), $m)) {
        $d = $m[1];
    } else {
        foreach (['telefone', 'tel', 'fone', 'whatsapp', 'whats'] as $k) {
            if (!empty($cfg[$k])) {
                $tmp = preg_replace('/\D+/', '', (string) $cfg[$k]) ?? '';
                if (strlen($tmp) >= 10) { $d = $tmp; break; }
            }
        }
    }
    if ($d !== '') {
        $hero_tel_href = 'tel:+' . (strpos($d, '55') === 0 && strlen($d) >= 12 ? $d : '55' . $d);
        $dLocal = (strlen($d) >= 12 && strpos($d, '55') === 0) ? substr($d, 2) : $d;
        if (strlen($dLocal) === 11) {
            $hero_tel_txt = sprintf('(%s) %s-%s', substr($dLocal, 0, 2), substr($dLocal, 2, 5), substr($dLocal, 7));
        } elseif (strlen($dLocal) === 10) {
            $hero_tel_txt = sprintf('(%s) %s-%s', substr($dLocal, 0, 2), substr($dLocal, 2, 4), substr($dLocal, 6));
        } else {
            $hero_tel_txt = $dLocal;
        }
    }
}

require __DIR__ . '/includes/header.php';
?>
<!-- HERO -->
<section class="hero wm" id="inicio" data-pause>
  <div class="bg" id="herobg">
    <img src="/img/hero-manutencao-painel-eletrico-movitek-extrema-mg.webp" alt="Técnico da MOVITEK realizando manutenção em painel elétrico industrial" fetchpriority="high">
  </div>
  <div class="sparks" aria-hidden="true">
    <?php for ($k = 0; $k < 14; $k++):
        $x  = (($k * 53) % 88) + 6;
        $t  = 7 + (($k * 5) % 7);
        $dl = -(($k * 3) % 9);
        $dx = (($k % 2) ? 1 : -1) * (10 + (($k * 7) % 40));
        $sz = 2 + ($k % 3);
    ?>
    <i style="left:<?= $x ?>%;--t:<?= $t ?>s;--dl:<?= $dl ?>s;--dx:<?= $dx ?>px;width:<?= $sz ?>px;height:<?= $sz ?>px"></i>
    <?php endfor; ?>
  </div>
  <div class="wrap">
    <div class="txt">
      <h1 class="ha" style="--d:.1s;margin-bottom:0">Manutenção Industrial</h1>
      <div class="h1-sub ha" style="--d:.2s">Atendimento para todo o Brasil.</div>
      <p class="ha" style="--d:.3s">Menos parada, mais performance. Manutenção industrial, automação, retrofit e engenharia aplicada para manter sua produção sempre em movimento.</p>
      <ul class="areas ha" style="--d:.45s"><li>Mecânica</li><li>Elétrica</li><li>Automação</li><li>Refrigeração</li></ul>
      <div class="cta ha" style="--d:.6s">
        <a class="btn fill" href="<?= h(zap()) ?>" target="_blank" rel="noopener"><?= icon('whats') ?> Solicitar Orçamento</a>
        <?php if ($hero_tel_txt !== ''): ?>
        <a class="btn out hero-tel" href="<?= h($hero_tel_href) ?>">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
          <?= h($hero_tel_txt) ?>
        </a>
        <?php endif; ?>
        <a class="btn out" href="/servicos">Conheça nossos serviços <?= icon('arrow') ?></a>
      </div>
    </div>
  </div>
</section>

<div class="mq" data-pause aria-hidden="true">
  <div class="mq-t">
    <?php for ($g = 0; $g < 6; $g++): ?>
    <div class="mq-g"><?php foreach ($faixa as $m): ?><span><?= h($m) ?></span><?php endforeach; ?></div>
    <?php endfor; ?>
  </div>
</div>
<section class="sec wm" id="sobre" data-wm="Engenharia">
  <div class="wrap about">
    <!-- FORMULÁRIO: DIAGNÓSTICO GRATUITO (no lugar da imagem) -->
    <div class="pic dg-wrap rv rl" id="diagnostico">
      <div class="dg">
        <div id="dgStepForm">
          <span class="dg-tag">Sem compromisso</span>
          <h3>Solicite um diagnóstico gratuito para sua indústria/fábrica</h3>
          <p class="dg-sub">Deixe seu contato e nossa equipe técnica fala com você.</p>
          <form id="dgForm" novalidate>
            <div class="dg-f">
              <label class="dg-l" for="dgNome">Nome</label>
              <input type="text" id="dgNome" name="nome" maxlength="120" autocomplete="name" placeholder="Seu nome" required>
            </div>
            <div class="dg-f">
              <label class="dg-l" for="dgEmpresa">Empresa</label>
              <input type="text" id="dgEmpresa" name="empresa" maxlength="140" autocomplete="organization" placeholder="Nome da empresa" required>
            </div>
            <div class="dg-f">
              <label class="dg-l" for="dgWhats">WhatsApp</label>
              <input type="tel" id="dgWhats" name="whatsapp" inputmode="numeric" autocomplete="tel-national" placeholder="(44) 99999-9999" maxlength="16" required>
            </div>

            <!-- honeypot anti-spam (não preencher) -->
            <input type="text" name="site" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px;opacity:0" aria-hidden="true">
            <input type="hidden" name="lgpd_versao" value="<?= h($lgpd_versao) ?>">
            <input type="hidden" name="origem" value="home-diagnostico">
            <input type="hidden" name="acao" value="diagnostico">

            <label class="dg-chk" for="dgLgpd">
              <input type="checkbox" id="dgLgpd" name="lgpd" value="1" required>
              <span>Concordo em ser contatado pela Movitek e com o uso dos meus dados (nome, empresa e WhatsApp) para esse fim, conforme a <a href="<?= h($privacidade_url) ?>" target="_blank" rel="noopener">Política de Privacidade</a>.</span>
            </label>

            <p class="dg-err" id="dgErr" role="alert" hidden></p>
            <button type="submit" class="btn fill dg-btn" id="dgSubmit">Solicitar diagnóstico gratuito</button>
          </form>
        </div>
        <div id="dgStepOk" class="dg-ok" hidden>
          <div class="dg-ok-ic" aria-hidden="true">&#10003;</div>
          <h3>Pedido recebido!</h3>
          <p class="dg-sub" id="dgOkMsg">Nossa equipe entrará em contato pelo WhatsApp em breve.</p>
        </div>
      </div>
    </div>
    <div class="rv" style="--d:.12s">
      <div class="eyebrow">Quem somos</div>
      <h2>Engenharia e Manutenção Industrial para Fábricas</h2>
      <p class="t">A <?= h($cfg['nome']) ?> é uma empresa especializada em soluções industriais integradas, com foco em entregar resultados seguros, eficientes e sustentáveis para indústrias de todos os portes.</p>
      <a class="btn line" href="/quem-somos">Conheça a <?= h($cfg['nome']) ?> <?= icon('arrow') ?></a>
    </div>
    <div class="feats rv rr" style="--d:.24s">
      <?php foreach ($sobre as $d): ?>
      <div class="feat">
        <?= icon($d[0]) ?>
        <div><h3><?= h($d[1]) ?></h3><p><?= h($d[2]) ?></p></div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<section class="sec wm" id="servicos" >
  <div class="wrap srv">
    <div class="rv rl">
      <div class="eyebrow">Nossos serviços</div>
      <h2>Serviços de Manutenção Industrial e Automação</h2>
      <p class="lead">Atuamos em diversas áreas da indústria, com equipe técnica especializada e foco em resultados.</p>
    </div>
    <div class="cards">
      <?php foreach ($servicos as $k => $s): ?>
      <article class="card rv rz" style="--d:<?= $k * 70 ?>ms">
        <a href="/servicos/<?= h($s[3]) ?>" style="color:inherit;text-decoration:none">
        <?= icon($s[0]) ?>
        <h3><?= h($s[1]) ?></h3>
        <p><?= h($s[2]) ?></p>
        </a>
      </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<section class="sec par-sec wm" id="parceiros" data-wm="Parceiros">
  <div class="wrap">
    <div class="head rv">
      <div class="eyebrow">Nossos parceiros</div>
      <h2>Clientes Atendidos com Manutenção e Automação Industrial em Todo o Brasil</h2>
      <p class="lead">Soluções em engenharia industrial para marcas que não podem parar.</p>
    </div>
    <div class="par">
      <?php foreach ($logos_parceiros as $k => $lg): ?>
      <div class="pt rv rz" style="--d:<?= $k * 90 ?>ms">
        <img src="/img/<?= h($lg[1]) ?>" alt="Logotipo <?= h($lg[0]) ?>, cliente da Movitek" loading="lazy" style="max-width:100%;max-height:72px;width:auto;height:auto;object-fit:contain">
      </div>
      <?php endforeach; ?>
    </div>
    <div class="tagline rv"><b>Movitek — Engenharia que move a indústria.</b></div>
    <!-- LGPD: permite reabrir as preferências de cookies a qualquer momento -->
  </div>
</section>
<section class="sec stats-sec wm" id="diferencial" data-wm="Resultados" data-pause>
  <div class="wrap">
    <div class="head rv">
      <div class="eyebrow">Nosso diferencial</div>
      <h2>Equipe Técnica Especializada</h2>
    </div>
    <div class="stats">
      <?php foreach ($numeros as $k => $n): ?>
      <div class="stat rv rz" style="--d:<?= $k * 140 ?>ms">
        <strong class="num" data-to="<?= h($n[0]) ?>" data-suf="<?= h($n[1]) ?>" data-dur="<?= 1700 + $k * 250 ?>"><?= h($n[0] . $n[1]) ?></strong>
        <span class="bar" style="--w:<?= h($n[4]) ?>"></span>
        <p class="st-t"><?= h($n[2]) ?></p>
        <p><?= h($n[3]) ?></p>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="sec esp-sec wm" id="especialidades" data-wm="Expertise">
  <div class="wrap">
    <div class="head rv">
      <div class="eyebrow">Nossas especialidades</div>
      <h2>Especialidades em Elétrica, Mecânica, Automação e Refrigeração</h2>
      <p class="lead">Elétrica, Mecânica, Automação e Refrigeração integradas para a continuidade da sua operação.</p>
    </div>
    <div class="esp">
      <?php foreach ($especialidades as $k => $e): ?>
      <article class="ep rv <?= $k % 2 ? 'rr' : 'rl' ?>" style="--d:<?= (int)($k / 2) * 120 ?>ms">
        <div class="ep-media">
          <img src="/img/<?= h($e[4]) ?>" alt="<?= h($e[1]) ?>" loading="lazy" width="800" height="500">
          <div class="ep-overlay"></div>
        </div>
        <div class="ep-content">
          <div class="ep-top">
            <?= icon($e[0]) ?>
            <h3><?= h($e[1]) ?></h3>
          </div>
          <p><?= h($e[2]) ?></p>
          <ul>
            <?php foreach ($e[3] as $it): ?>
            <li><?= icon('arrow') ?><div><b><?= h($it[0]) ?></b><span><?= h($it[1]) ?></span></div></li>
            <?php endforeach; ?>
          </ul>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="sec proc-sec wm" id="processo" data-wm="Processo">
  <div class="wrap proc">
    <div class="rv rl">
      <div class="eyebrow">Nosso processo</div>
      <h2>Processo de Manutenção e Automação Industrial: do Diagnóstico à Validação</h2>
    </div>
    <div class="steps">
      <?php foreach ($etapas as $k => $e): ?>
      <div class="step rv rz" style="--d:<?= $k * 130 ?>ms">
        <?= icon($e[0]) ?>
        <h3><?= h($e[1]) ?></h3>
        <p><?= h($e[2]) ?></p>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="sec light wm" id="projetos" data-wm="Projetos">
  <div class="wrap prj">
    <div class="rv rl">
      <div class="eyebrow">Projetos e cases</div>
      <h2>Projetos e Cases de Automação e Manutenção Industrial</h2>
      <p class="lead">Veja alguns dos projetos e serviços que já entregamos para nossos clientes.</p>
      <a class="btn dark" href="/projetos">Ver todos os projetos <?= icon('arrow') ?></a>
    </div>
    <div class="pcards">
      <?php foreach (array_slice($projetos, 0, 3) as $k => $p): ?>
      <article class="pc rv" style="--d:<?= $k * 120 ?>ms">
        <div class="im">
          <?= imagem($p[0], $p[3], $p[1]) ?>
          <span class="tag"><?= h($p[2]) ?></span>
        </div>
        <div class="bd">
          <h3><?= h($p[3]) ?></h3>
          <p><?= h($p[4]) ?></p>
          <a href="<?= h(zap('Olá! Quero saber mais sobre o projeto: ' . $p[3])) ?>" target="_blank" rel="noopener">Saiba mais <?= icon('arrow') ?></a>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php
/* Artigos mais recentes: máximo 4, todos do mesmo tamanho */
$posts_home = array_slice((array) get_posts(3), 0, 3);
?>
<section class="sec light blog-home wm" id="artigos" data-wm="Artigos">
  <div class="wrap">
    <div class="head-row rv">
      <div>
        <div class="eyebrow">Artigos e dicas</div>
        <h2>Artigos sobre Manutenção, Automação e Normas Industriais</h2>
        <p class="lead" style="margin-bottom:0">Manutenção, automação, normas e melhores práticas — conteúdo da equipe Movitek.</p>
      </div>
      <a class="btn dark" href="/blog/">Ver todos os artigos <?= icon('arrow') ?></a>
    </div>

    <?php if ($posts_home): ?>
    <div class="bl-grid">
      <?php foreach ($posts_home as $k => $p): $n = blog_norm($p); ?>
      <article class="bl-card rv" style="--d:<?= $k * 90 ?>ms">
        <div class="bl-m"><?= blog_media($n) ?></div>
        <div class="bl-cb">
          <?php if ($n['cat'] !== ''): ?><span class="bl-tag"><?= h($n['cat']) ?></span><?php endif; ?>
          <h3><a href="/blog/<?= h($n['slug']) ?>"><?= h($n['titulo']) ?></a></h3>
          <p class="bl-ex"><?= h(blog_trecho($n['resumo'], 110)) ?></p>
          <div class="bl-foot">
            <?= blog_meta_html($n) ?>
            <span class="bl-more">Ler artigo <?= icon('arrow') ?></span>
          </div>
        </div>
      </article>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- NEWSLETTER -->

    <!-- NEWSLETTER -->
    <div class="nl-box rv" id="newsletter">
      <div class="nl-txt">
        <h3>Newsletter de Manutenção e Automação Industrial</h3>
        <p>Assine a newsletter da Movitek e receba conteúdo técnico sobre manutenção e automação industrial.</p>
      </div>
      <div class="nl-form" id="nlQuick" role="group" aria-label="Assinar newsletter">
        <input type="email" id="nlEmailQuick" placeholder="Digite seu e-mail" autocomplete="email" aria-label="Seu e-mail">
        <button type="button" id="nlOpen" class="btn fill">Assinar</button>
      </div>
      <p class="nl-err" id="nlQuickErr" role="alert" hidden></p>
      <p class="nl-priv">Ao assinar, você será direcionado a confirmar seus dados e o consentimento. Saiba como tratamos seus dados na <a href="<?= h($privacidade_url) ?>" target="_blank" rel="noopener">Política de Privacidade</a>.</p>
    </div>
  </div>
</section>

<!-- JANELA (MODAL) DA NEWSLETTER -->
<div class="nl-ov" id="nlModal" hidden>
  <div class="nl-dlg" role="dialog" aria-modal="true" aria-labelledby="nlTitle">
    <button type="button" class="nl-x" id="nlClose" aria-label="Fechar">&times;</button>
    <div id="nlStepForm">
      <h3 id="nlTitle">Quase lá! Complete sua assinatura</h3>
      <p class="nl-sub">Informe seus dados para receber os artigos e novidades da Movitek.</p>
      <form id="nlForm" novalidate>
        <label for="nlNome">Nome</label>
        <input type="text" id="nlNome" name="nome" maxlength="120" autocomplete="name" placeholder="Seu nome completo" required>

        <label for="nlEmail">E-mail</label>
        <input type="email" id="nlEmail" name="email" maxlength="190" autocomplete="email" placeholder="voce@empresa.com.br" required>

        <label for="nlWhats">WhatsApp</label>
        <input type="tel" id="nlWhats" name="whatsapp" inputmode="numeric" autocomplete="tel-national" placeholder="(44) 99999-9999" maxlength="16" required>

        <!-- honeypot anti-spam (não preencher) -->
        <input type="text" name="site" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px;opacity:0" aria-hidden="true">

        <!-- LGPD: versão do texto aceito (o servidor deve gravar junto com data/hora e IP) -->
        <input type="hidden" name="lgpd_versao" value="<?= h($lgpd_versao) ?>">

        <label class="nl-chk" for="nlLgpd">
          <input type="checkbox" id="nlLgpd" name="lgpd" value="1" required aria-describedby="nlLgpdTxt">
          <span id="nlLgpdTxt">Concordo em receber comunicações da Movitek por e-mail e WhatsApp e com o tratamento dos meus dados pessoais (nome, e-mail e WhatsApp) para esse fim, conforme a <a href="<?= h($privacidade_url) ?>" target="_blank" rel="noopener">Política de Privacidade</a> e a LGPD. Posso cancelar quando quiser.</span>
        </label>

        <p class="nl-err" id="nlErr" role="alert" hidden></p>
        <button type="submit" class="btn fill nl-submit" id="nlSubmit">Confirmar assinatura</button>
      </form>
    </div>
    <div id="nlStepOk" hidden>
      <div class="nl-ok-ic" aria-hidden="true">&#10003;</div>
      <h3>Inscrição realizada!</h3>
      <p class="nl-sub" id="nlOkMsg">Obrigado por assinar a newsletter da Movitek.</p>
      <button type="button" class="btn fill" id="nlOkClose">Fechar</button>
    </div>
  </div>
</div>

<style>
/* ---- Newsletter ---- */
.nl-box{margin-top:48px;padding:32px 36px;border-radius:16px;background:#0f1b2d;color:#fff;display:grid;grid-template-columns:1.2fr 1fr;gap:24px;align-items:center}
.nl-box>*{min-width:0}
.nl-box h3{margin:0 0 6px;font-size:1.35rem;color:#fff}
.nl-box p{margin:0;opacity:.85;line-height:1.5}
.nl-form{display:flex;gap:10px}
.nl-form input{flex:1;min-width:0;padding:14px 16px;border-radius:10px;border:1px solid rgba(255,255,255,.2);background:rgba(255,255,255,.08);color:#fff;font:inherit}
.nl-form input::placeholder{color:rgba(255,255,255,.6)}
.nl-form input:focus{outline:2px solid var(--accent,#f58220);outline-offset:1px}
.nl-form .btn{white-space:nowrap;cursor:pointer;border:0}
.nl-box .nl-err{grid-column:1/-1;color:#ffb4a8;font-size:.9rem}
.nl-box .nl-priv{grid-column:1/-1;font-size:.8rem;opacity:.7;line-height:1.5}
.nl-box .nl-priv a{color:inherit;text-decoration:underline}
.nl-ov{position:fixed;inset:0;z-index:9999;background:rgba(8,14,24,.7);display:flex;align-items:flex-start;justify-content:center;padding:16px;overflow-y:auto;overscroll-behavior:contain;-webkit-overflow-scrolling:touch}
.nl-ov[hidden]{display:none}
.nl-dlg{position:relative;width:100%;max-width:460px;margin:auto;background:#fff;color:#14202e;border-radius:16px;padding:32px 28px;box-shadow:0 24px 60px rgba(0,0,0,.35);animation:nlIn .25s ease;box-sizing:border-box}
@keyframes nlIn{from{opacity:0;transform:translateY(14px) scale(.98)}to{opacity:1;transform:none}}
.nl-dlg h3{margin:0 0 6px;font-size:1.3rem;color:#0f1b2d}
.nl-sub{margin:0 0 18px;color:#52606f;line-height:1.5}
.nl-dlg label{display:block;margin:12px 0 6px;font-weight:600;font-size:.9rem}
.nl-dlg input[type=text],.nl-dlg input[type=email],.nl-dlg input[type=tel]{width:100%;padding:13px 14px;border:1px solid #cfd8e3;border-radius:10px;font:inherit;box-sizing:border-box;background:#fff;color:#14202e}
.nl-dlg input:focus{outline:2px solid var(--accent,#f58220);outline-offset:1px;border-color:transparent}
.nl-dlg .nl-chk{display:flex;gap:10px;align-items:flex-start;margin-top:16px;font-weight:400;font-size:.82rem;color:#52606f;line-height:1.45}
.nl-dlg .nl-chk input{margin-top:3px;flex:0 0 auto;width:18px;height:18px}
.nl-dlg .nl-chk a{color:#0f1b2d;text-decoration:underline;font-weight:600}
.nl-dlg .nl-err{color:#c0392b;font-size:.88rem;margin:12px 0 0}
.nl-submit{width:100%;margin-top:18px;cursor:pointer;border:0;justify-content:center}
.nl-submit[disabled]{opacity:.65;cursor:wait}
.nl-x{position:absolute;top:10px;right:14px;background:none;border:0;font-size:1.8rem;line-height:1;color:#7a8896;cursor:pointer}
.nl-x:hover{color:#14202e}
#nlStepOk{text-align:center}
.nl-ok-ic{width:60px;height:60px;margin:0 auto 14px;border-radius:50%;background:#e6f6ec;color:#1e9e55;display:flex;align-items:center;justify-content:center;font-size:30px}
body.nl-lock{overflow:hidden}

/* ---- Newsletter: ajustes para tablet e celular ---- */
@media(max-width:820px){
  .nl-box{grid-template-columns:1fr;gap:16px;margin-top:32px;padding:26px 22px}
  .nl-box h3{font-size:1.2rem}
  /* 16px evita o zoom automático do iOS ao focar nos campos */
  .nl-form input,
  .nl-dlg input[type=text],.nl-dlg input[type=email],.nl-dlg input[type=tel]{font-size:16px}
}
@media(max-width:560px){
  .nl-box{padding:22px 16px;border-radius:14px}
  .nl-form{flex-direction:column;gap:10px}
  .nl-form input{flex:0 0 auto;width:100%;box-sizing:border-box;min-height:48px}
  .nl-form .btn{width:100%;box-sizing:border-box;min-height:48px;justify-content:center;text-align:center}
  .nl-ov{padding:max(12px,env(safe-area-inset-top)) max(12px,env(safe-area-inset-right)) max(12px,env(safe-area-inset-bottom)) max(12px,env(safe-area-inset-left))}
  .nl-dlg{padding:28px 18px 22px;border-radius:14px}
  .nl-dlg h3{padding-right:36px;font-size:1.2rem}
  .nl-dlg input[type=text],.nl-dlg input[type=email],.nl-dlg input[type=tel]{min-height:48px}
  .nl-dlg .nl-chk{font-size:.8rem}
  .nl-submit{min-height:50px}
  .nl-x{top:6px;right:6px;width:44px;height:44px;display:flex;align-items:center;justify-content:center}
}

/* ---- Artigos (home): grade com cards do mesmo tamanho (máx. 4) ---- */
.bl-home .bl-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:18px;align-items:stretch}
.bl-home .bl-card{position:relative;display:flex;flex-direction:column;height:100%;min-width:0;background:#fff;border:1px solid #e3e8ef;border-radius:14px;overflow:hidden;transition:box-shadow .2s,transform .2s}
.bl-home .bl-card:hover{box-shadow:0 10px 28px rgba(15,27,45,.12);transform:translateY(-3px)}
.bl-home .bl-card .bl-m{position:relative;aspect-ratio:16/10;overflow:hidden;margin:0;flex:0 0 auto}
.bl-home .bl-card .bl-m img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;display:block}
.bl-home .bl-cb{display:flex;flex-direction:column;flex:1 1 auto;padding:16px 18px 18px;min-width:0}
.bl-home .bl-tag{font-size:12px;margin-bottom:6px}
.bl-home .bl-card h3{font-size:17px;line-height:1.3;margin:0 0 8px;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.bl-home .bl-card h3 a{color:inherit;text-decoration:none}
/* a card inteiro vira clicável */
.bl-home .bl-card h3 a::after{content:"";position:absolute;inset:0;z-index:1}
.bl-home .bl-card .bl-ex{margin:0 0 12px;font-size:14px;line-height:1.5;color:#5a5f67;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.bl-home .bl-foot{margin-top:auto}
.bl-home .bl-meta{font-size:13px;gap:4px 14px;margin-bottom:10px}
.bl-home .bl-meta .ic{width:13px;height:13px}
.bl-home .bl-more{font-size:14px}
@media(max-width:1100px){
  .bl-home .bl-grid{grid-template-columns:repeat(2,1fr)}
}
@media(max-width:600px){
  .bl-home .bl-grid{grid-template-columns:1fr;gap:14px}
}

</style>

<style>
/* ---- Telefone visível no topo (ao lado do WhatsApp) ---- */
.hero .cta{flex-wrap:wrap;align-items:center}
.hero .btn.hero-tel{
  display:inline-flex;align-items:center;gap:8px;white-space:nowrap;
  background:rgba(255,255,255,.06);
  border-color:rgba(255,255,255,.28);
  -webkit-backdrop-filter:blur(8px);backdrop-filter:blur(8px);
}
.hero .btn.hero-tel svg{flex:0 0 auto;color:var(--accent,#f58220)}
.hero .btn.hero-tel:hover{border-color:var(--accent,#f58220);background:rgba(245,130,32,.14)}

/* ---- Diagnóstico gratuito (formulário meio transparente / glass no lugar da imagem de "Quem somos") ---- */
/* neutraliza estilos da antiga imagem (.pic) para o formulário não ser cortado */
.about .pic.dg-wrap{
  aspect-ratio:auto!important;height:auto!important;min-height:0!important;max-height:none!important;
  overflow:visible!important;background:none!important;border:0!important;box-shadow:none!important;padding:0!important;
  align-self:center;min-width:0;
}
.about .pic.dg-wrap::before,.about .pic.dg-wrap::after{content:none!important;display:none!important}
.dg{
  position:relative;overflow:hidden;
  width:100%;max-width:420px;margin:0 auto;box-sizing:border-box;
  padding:26px 24px;border-radius:18px;
  background:linear-gradient(155deg,rgba(20,30,46,.52) 0%,rgba(10,15,24,.36) 100%);
  -webkit-backdrop-filter:blur(14px) saturate(140%);
  backdrop-filter:blur(14px) saturate(140%);
  color:#fff;
  border:1px solid rgba(255,255,255,.14);
  box-shadow:0 22px 48px rgba(0,0,0,.38),inset 0 1px 0 rgba(255,255,255,.14);
}
.dg::before{
  content:"";position:absolute;top:0;left:24px;right:24px;height:2px;
  background:linear-gradient(90deg,transparent,rgba(245,130,32,.85),transparent);
  pointer-events:none;
}
.dg [hidden]{display:none!important}
.dg-tag{
  display:inline-block;margin-bottom:10px;padding:4px 10px;border-radius:999px;
  background:rgba(245,130,32,.14);border:1px solid rgba(245,130,32,.36);
  font-size:.68rem;font-weight:700;letter-spacing:.09em;text-transform:uppercase;
  color:var(--accent,#f58220);
}
.dg h3{margin:0 0 6px;font-size:1.2rem;line-height:1.28;letter-spacing:-.01em;color:#fff}
.dg-sub{margin:0 0 16px;font-size:.88rem;line-height:1.45;color:rgba(255,255,255,.72)}
.dg form{display:grid;gap:12px;margin:0}
.dg-f{min-width:0}
.dg .dg-l{display:block;margin:0 0 5px;font-size:.78rem;font-weight:600;letter-spacing:.01em;color:rgba(255,255,255,.86)}
.dg input[type=text],.dg input[type=tel]{
  display:block;width:100%;box-sizing:border-box;min-height:46px;margin:0;padding:10px 14px;
  border-radius:11px;border:1px solid rgba(255,255,255,.15);
  background:rgba(255,255,255,.05);color:#fff;font:inherit;font-size:16px;
  transition:border-color .2s,background-color .2s,box-shadow .2s;
}
.dg input[type=text]:hover,.dg input[type=tel]:hover{
  border-color:rgba(255,255,255,.26);background:rgba(255,255,255,.08);
}
.dg input::placeholder{color:rgba(255,255,255,.45)}
.dg input:focus{
  outline:none;border-color:var(--accent,#f58220);
  background:rgba(255,255,255,.09);
  box-shadow:0 0 0 3px rgba(245,130,32,.22);
}
.dg .dg-chk{display:flex;gap:10px;align-items:flex-start;margin:2px 0 0;font-size:.75rem;line-height:1.45;font-weight:400;color:rgba(255,255,255,.7);cursor:pointer}
.dg .dg-chk input{flex:0 0 auto;width:17px;height:17px;margin:2px 0 0;accent-color:var(--accent,#f58220)}
.dg .dg-chk a{color:#fff;text-decoration:underline;font-weight:600}
.dg-err{margin:0;font-size:.84rem;line-height:1.4;color:#ffb4a8}
.dg .dg-btn{
  width:100%;box-sizing:border-box;min-height:48px;margin:2px 0 0;border-radius:11px;
  justify-content:center;text-align:center;border:0;cursor:pointer;white-space:normal;
  box-shadow:0 10px 24px rgba(245,130,32,.25);
  transition:transform .2s,box-shadow .2s,filter .2s;
}
.dg .dg-btn:hover:not([disabled]){
  transform:translateY(-1px);box-shadow:0 14px 28px rgba(245,130,32,.34);filter:brightness(1.05);
}
.dg .dg-btn[disabled]{opacity:.65;cursor:wait}
.dg-ok{text-align:center;padding:12px 0}
.dg-ok .dg-sub{margin-bottom:0}
.dg-ok-ic{
  width:56px;height:56px;margin:0 auto 12px;border-radius:50%;
  background:rgba(30,158,85,.18);border:1px solid rgba(76,217,138,.36);color:#4cd98a;
  display:flex;align-items:center;justify-content:center;font-size:28px;
}
@media(max-width:820px){
  .dg{max-width:520px}
}
@media(max-width:560px){
  .dg{padding:22px 16px;border-radius:16px;max-width:none}
  .dg h3{font-size:1.1rem}
  .dg-sub{font-size:.86rem;margin-bottom:14px}
}
</style>

<script>
(function () {
  var modal   = document.getElementById('nlModal');
  var quick   = document.getElementById('nlEmailQuick');
  var quickEr = document.getElementById('nlQuickErr');
  var form    = document.getElementById('nlForm');
  var fNome   = document.getElementById('nlNome');
  var fEmail  = document.getElementById('nlEmail');
  var fWhats  = document.getElementById('nlWhats');
  var fLgpd   = document.getElementById('nlLgpd');
  var err     = document.getElementById('nlErr');
  var btn     = document.getElementById('nlSubmit');
  var stepF   = document.getElementById('nlStepForm');
  var stepOk  = document.getElementById('nlStepOk');
  var okMsg   = document.getElementById('nlOkMsg');
  var lastFocus = null;

  var emailRe = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

  function showErr(el, msg) { el.textContent = msg; el.hidden = !msg; }

  function openModal() {
    var email = quick.value.trim();
    if (!emailRe.test(email)) {
      showErr(quickEr, 'Digite um e-mail válido para assinar.');
      quick.focus();
      return;
    }
    showErr(quickEr, '');
    lastFocus = document.activeElement;
    fEmail.value = email;
    showErr(err, '');
    stepF.hidden = false;
    stepOk.hidden = true;
    modal.hidden = false;
    modal.scrollTop = 0;
    document.body.classList.add('nl-lock');
    setTimeout(function () { fNome.focus(); }, 50);
  }

  function closeModal() {
    modal.hidden = true;
    document.body.classList.remove('nl-lock');
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }

  document.getElementById('nlOpen').addEventListener('click', openModal);
  quick.addEventListener('keydown', function (e) {
    if (e.key === 'Enter') { e.preventDefault(); openModal(); }
  });
  quick.addEventListener('input', function () { showErr(quickEr, ''); });

  document.getElementById('nlClose').addEventListener('click', closeModal);
  document.getElementById('nlOkClose').addEventListener('click', closeModal);
  modal.addEventListener('mousedown', function (e) { if (e.target === modal) closeModal(); });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !modal.hidden) closeModal();
  });

  // Celular: mantém o campo focado visível quando o teclado abre
  [fNome, fEmail, fWhats].forEach(function (el) {
    el.addEventListener('focus', function () {
      if (window.innerWidth > 820) return;
      setTimeout(function () {
        try { el.scrollIntoView({ block: 'center', behavior: 'smooth' }); } catch (e) {}
      }, 300);
    });
  });

  // Máscara do WhatsApp: (99) 99999-9999
  fWhats.addEventListener('input', function () {
    var d = fWhats.value.replace(/\D/g, '').slice(0, 11);
    var out = d;
    if (d.length > 10)      out = '(' + d.slice(0, 2) + ') ' + d.slice(2, 7) + '-' + d.slice(7);
    else if (d.length > 6)  out = '(' + d.slice(0, 2) + ') ' + d.slice(2, 6) + '-' + d.slice(6);
    else if (d.length > 2)  out = '(' + d.slice(0, 2) + ') ' + d.slice(2);
    else if (d.length > 0)  out = '(' + d;
    fWhats.value = out;
  });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    showErr(err, '');

    var nome = fNome.value.trim();
    var email = fEmail.value.trim();
    var wDig = fWhats.value.replace(/\D/g, '');

    if (nome.length < 2)            { showErr(err, 'Informe seu nome.'); fNome.focus(); return; }
    if (!emailRe.test(email))       { showErr(err, 'Informe um e-mail válido.'); fEmail.focus(); return; }
    if (wDig.length < 10 || wDig.length > 11) { showErr(err, 'Informe um WhatsApp válido com DDD.'); fWhats.focus(); return; }
    if (!fLgpd.checked)             { showErr(err, 'Marque a caixa de concordância para continuar.'); return; }

    btn.disabled = true;
    var original = btn.textContent;
    btn.textContent = 'Enviando...';

    fetch('/newsletter', {
      method: 'POST',
      body: new FormData(form),
      headers: { 'Accept': 'application/json' }
    })
    .then(function (r) { return r.json().catch(function () { return { ok: false, msg: 'Resposta inválida do servidor.' }; }); })
    .then(function (j) {
      if (j.ok) {
        okMsg.textContent = j.msg || 'Obrigado por assinar a newsletter da Movitek.';
        stepF.hidden = true;
        stepOk.hidden = false;
        quick.value = '';
        form.reset();
      } else {
        showErr(err, j.msg || 'Não foi possível concluir. Tente novamente.');
      }
    })
    .catch(function () { showErr(err, 'Falha de conexão. Tente novamente.'); })
    .then(function () { btn.disabled = false; btn.textContent = original; });
  });
})();
</script>

<script>
/* ---- Diagnóstico gratuito: validação, máscara e envio (o próprio index.php grava em data/diagnosticos.json) ---- */
(function () {
  var form = document.getElementById('dgForm');
  if (!form) return;

  var fNome    = document.getElementById('dgNome');
  var fEmpresa = document.getElementById('dgEmpresa');
  var fWhats   = document.getElementById('dgWhats');
  var fLgpd    = document.getElementById('dgLgpd');
  var err      = document.getElementById('dgErr');
  var btn      = document.getElementById('dgSubmit');
  var stepF    = document.getElementById('dgStepForm');
  var stepOk   = document.getElementById('dgStepOk');
  var okMsg    = document.getElementById('dgOkMsg');

  function showErr(msg) { err.textContent = msg; err.hidden = !msg; }

  // Máscara do WhatsApp: (99) 99999-9999
  fWhats.addEventListener('input', function () {
    var d = fWhats.value.replace(/\D/g, '').slice(0, 11);
    var out = d;
    if (d.length > 10)      out = '(' + d.slice(0, 2) + ') ' + d.slice(2, 7) + '-' + d.slice(7);
    else if (d.length > 6)  out = '(' + d.slice(0, 2) + ') ' + d.slice(2, 6) + '-' + d.slice(6);
    else if (d.length > 2)  out = '(' + d.slice(0, 2) + ') ' + d.slice(2);
    else if (d.length > 0)  out = '(' + d;
    fWhats.value = out;
  });

  // Celular: mantém o campo focado visível quando o teclado abre
  [fNome, fEmpresa, fWhats].forEach(function (el) {
    el.addEventListener('focus', function () {
      if (window.innerWidth > 820) return;
      setTimeout(function () {
        try { el.scrollIntoView({ block: 'center', behavior: 'smooth' }); } catch (e) {}
      }, 300);
    });
  });

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    showErr('');

    var nome    = fNome.value.trim();
    var empresa = fEmpresa.value.trim();
    var wDig    = fWhats.value.replace(/\D/g, '');

    if (nome.length < 2)    { showErr('Informe seu nome.'); fNome.focus(); return; }
    if (empresa.length < 2) { showErr('Informe o nome da empresa.'); fEmpresa.focus(); return; }
    if (wDig.length < 10 || wDig.length > 11) { showErr('Informe um WhatsApp válido com DDD.'); fWhats.focus(); return; }
    if (!fLgpd.checked)     { showErr('Marque a caixa de concordância para continuar.'); return; }

    btn.disabled = true;
    var original = btn.textContent;
    btn.textContent = 'Enviando...';

    fetch(window.location.pathname + window.location.search, {
      method: 'POST',
      body: new FormData(form),
      headers: { 'Accept': 'application/json' }
    })
    .then(function (r) { return r.json().catch(function () { return { ok: false, msg: 'Resposta inválida do servidor.' }; }); })
    .then(function (j) {
      if (j.ok) {
        okMsg.textContent = j.msg || 'Nossa equipe entrará em contato pelo WhatsApp em breve.';
        stepF.hidden = true;
        stepOk.hidden = false;
        form.reset();
        // Rastreamento de conversão (GA4 / GTM), se estiverem instalados
        try {
          if (window.gtag) gtag('event', 'generate_lead', { form_name: 'diagnostico_gratuito' });
          if (window.dataLayer) window.dataLayer.push({ event: 'generate_lead', form_name: 'diagnostico_gratuito' });
        } catch (x) {}
      } else {
        showErr(j.msg || 'Não foi possível concluir. Tente novamente.');
      }
    })
    .catch(function () { showErr('Falha de conexão. Tente novamente.'); })
    .then(function () { btn.disabled = false; btn.textContent = original; });
  });
})();
</script>


<?php
$termos = [
    ['Manutenção Industrial em Extrema - MG',       '/servicos'],
    ['Manutenção Elétrica Industrial',         '/servicos/manutencao-eletrica'],
    ['Automação Industrial',                   '/servicos/automacao-industrial'],
    ['Manutenção Mecânica Industrial',         '/servicos/manutencao-mecanica'],
    ['Refrigeração Industrial',                '/servicos/refrigeracao-industrial'],
    ['Retrofit de Máquinas',                   '/servicos/retrofit-de-maquinas'],
    ['Laudo Elétrico NR-10',                   '/blog/nr-10-laudos-eletricos-obrigatorios'],
    ['Manutenção de Máquinas de Embalagem',    '/servicos/manutencao-mecanica'],
    ['Painel Elétrico Industrial',             '/projetos'],
    ['Projetos Elétricos Industriais',         '/servicos/projetos-e-melhorias'],
];
?>
<section class="sec termos-sec" id="termos-buscados" aria-labelledby="termosTit">
  <div class="wrap termos-in">
    <h2 id="termosTit" class="rv">Serviços Mais Buscados na <span><?= h($cfg['nome']) ?></span>:</h2>
    <ul class="termos-list rv">
      <?php foreach ($termos as $t): ?>
      <li><?= icon('checkc') ?><a href="<?= h($t[1]) ?>"><?= h($t[0]) ?></a></li>
      <?php endforeach; ?>
    </ul>
  </div>
</section>


<link rel="icon" type="image/png" href="/img/favicon.png">
<link rel="apple-touch-icon" href="/img/favicon.png">
<?php require __DIR__ . '/includes/lgpd.php'; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
