<?php /** The page for the card, see FormGateway. @var array $page from Payments::page() */ ?>
<!DOCTYPE html>
<html lang="<?= e(app()->getLocale()) ?>">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title><?= e(__('Payment')) ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f5f5f4;color:#1c1917;font:16px/1.5 system-ui,sans-serif}
main{max-width:26rem;margin:8vh auto;padding:2rem;background:#fff;border-radius:1rem;box-shadow:0 1px 3px #0002}
h1{margin:0;font-size:1rem;font-weight:500;color:#57534e}.sum{margin:0 0 1.5rem;font-size:2rem;font-weight:600}
label{display:block;margin:1rem 0 .25rem;font-size:.875rem}.field{height:3rem;padding:0 .75rem;border:1px solid #a8a29e;border-radius:.5rem}
.braintree-hosted-fields-focused{border-color:#1c1917;box-shadow:0 0 0 1px #1c1917}.braintree-hosted-fields-invalid{border-color:#b91c1c}
.row{display:grid;grid-template-columns:1fr 1fr;gap:1rem}#error{color:#b91c1c}#error:empty{display:none}
button{width:100%;height:3rem;margin-top:1.5rem;border:0;border-radius:.5rem;background:#1c1917;color:#fff;font:inherit;font-weight:600;cursor:pointer}
button:disabled{opacity:.5;cursor:default}a{display:block;margin-top:1rem;text-align:center;color:#57534e}
@media(max-width:30rem){main{margin:0;min-height:100vh;border-radius:0}}
</style>
</head>
<body>
<main>
<h1><?= e($page['about']) ?></h1><p class="sum"><?= e($page['sum']) ?></p>
<form id="pay">
<script>
const page = {
    submit: null,
    button: () => document.querySelector('#pay button'),
    ready() { this.button().disabled = false; },
    error(text) { document.getElementById('error').textContent = text || <?= json_encode(__('The payment does not work now, try again or choose another way to pay'), JSON_HEX_TAG) ?>; },
    async send() {
        this.button().disabled = true;
        document.getElementById('error').textContent = '';
        try {
            const fields = await this.submit();
            const answer = await fetch(location.href, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'Accept-Language': document.documentElement.lang }, body: JSON.stringify(fields) });
            const { url, message } = await answer.json();
            if (url) return location.assign(url);
            this.error(message);
        } catch (e) {
            this.error(e instanceof TypeError || e instanceof SyntaxError ? '' : e.message);
        }
        this.ready();
    },
};
</script>
<?= $page['form'] ?>

<p id="error" role="alert"></p>
<button disabled><?= e(__('Pay')) ?></button>
</form>
<a href="<?= e($page['cancel']) ?>"><?= e(__('Back to the store')) ?></a>
</main>
<script>document.getElementById('pay').addEventListener('submit', e => { e.preventDefault(); page.send(); });</script>
</body>
</html>
