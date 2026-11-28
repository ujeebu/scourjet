// The person's words sent again the other way, from a reply (_cc_reply): "Send it as a change" under the reply to a question
// ([data-cc-resend], AssistReply::question or an answer that read a change) sends them as a change (the hidden #cmp-as-change set
// to 1, so the server takes them down the change path even though they ask); "Ask it as a question" under a note ([data-cc-ask])
// asks them of the assistant (#cmp-as-question set to 1, so it answers them even though they read as a change). The words go back
// into the prompt and the form is sent. Once that send is answered, or fails, both fields are set back, so the next message is
// read as it is typed.
// One job, no globals: an ES module.
const form = document.getElementById('cmp-form');
const text = document.getElementById('cmp-text');
const asChange = document.getElementById('cmp-as-change');
const asQuestion = document.getElementById('cmp-as-question');

if (form && text && asChange) {
  document.addEventListener('click', (e) => {
    const b = e.target.closest && e.target.closest('[data-cc-resend], [data-cc-ask]');
    if (!b) return;
    const ask = b.hasAttribute('data-cc-ask');
    if (ask && !asQuestion) return;
    e.preventDefault();
    if (window.sjHold && window.sjHold.blocks(form)) return;   // a change on its way: nothing is set, nothing sent (sj.js)
    (ask ? asQuestion : asChange).value = '1';
    text.value = b.getAttribute(ask ? 'data-cc-ask' : 'data-cc-resend') || '';
    text.dispatchEvent(new Event('input', { bubbles: true }));   // the prompt grows to its words (cc.js)
    if (form.requestSubmit) form.requestSubmit(); else form.submit();
  });
  form.addEventListener('htmx:afterRequest', () => { asChange.value = ''; if (asQuestion) asQuestion.value = ''; });
}
