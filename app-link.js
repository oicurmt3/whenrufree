  (function () {
    var api = 'api.php';
    var signedIn = false;
    var csrf = null;

    function $(id) { return document.getElementById(id); }

    function getJson(url) {
      return fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json(); });
    }

    function post(action) {
      return getJson(api + '?action=csrf_token').then(function (t) {
        csrf = t.csrf_token;
        return fetch(api + '?action=' + action, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf, Accept: 'application/json' },
          body: '{}'
        });
      }).then(function (r) { return r.json(); });
    }

    function showSignIn(methods) {
      $('intro').textContent = 'You are not signed in yet.';
      $('signin').hidden = false;
      if (methods && methods.google === false) $('google').hidden = true;
      if (methods && methods.facebook === false) $('facebook').hidden = true;
    }

    function showHandoff(code, name) {
      $('intro').textContent = 'Almost done - hand the code to the app.';
      $('handoff').hidden = false;
      $('who').textContent = name || 'your account';
      $('code').textContent = code;
      var link = 'whenrufree://auth?code=' + encodeURIComponent(code);
      $('openApp').setAttribute('href', link);
      $('status').textContent = 'This code works once, for 5 minutes.';

      $('copy').addEventListener('click', function () {
        if (navigator.clipboard) {
          navigator.clipboard.writeText(code).then(function () {
            $('status').textContent = 'Copied.';
          });
        }
      });

      // Try the hand-off straight away; the button stays as the fallback.
      window.location.href = link;
    }

    getJson(api + '?action=account_me').then(function (me) {
      signedIn = !!(me && me.signed_in);
      if (!signedIn) {
        showSignIn(me && me.methods);
        return;
      }
      return post('account_app_link_mint').then(function (res) {
        if (res && res.code) {
          showHandoff(res.code, me.display_name || me.username);
        } else {
          $('intro').textContent = 'Could not create a sign-in code.';
          $('intro').className = 'error';
        }
      });
    }).catch(function () {
      $('intro').textContent = 'Could not reach the server. Check your connection and reload.';
      $('intro').className = 'error';
    });
  })();
  