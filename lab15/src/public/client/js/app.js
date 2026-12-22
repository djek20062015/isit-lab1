const el=id=>document.getElementById(id);const panel=el('login-panel'),workspace=el('workspace');
function text(id,value){el(id).textContent=value;}
function showLogin(message=''){panel.classList.remove('hidden');workspace.classList.add('hidden');el('logout').classList.add('hidden');el('event-rows').replaceChildren();text('login-error',message)}
function showWorkspace(){panel.classList.add('hidden');workspace.classList.remove('hidden');el('logout').classList.remove('hidden');text('identity',`${session.user.name} · ${session.user.role}`);el('editor').classList.toggle('hidden',session.user.role==='viewer')}
function notice(message,bad=false){text('notice',message);el('notice').className=bad?'error':'ok'}
function showError(e){notice(e.status===503?'База данных недоступна':e.message,true)}
function makeButton(label,handler,cls=''){const b=document.createElement('button');b.type='button';b.textContent=label;b.className=cls;b.addEventListener('click',handler);return b}
let requestId=0, searchOffset=0;
function highlighted(target, fragment, fallback){
  if(!fragment){target.textContent=fallback;return;}
  const parsed=new DOMParser().parseFromString(fragment,'text/html');
  for(const node of parsed.body.childNodes){
    if(node.nodeType===1 && node.tagName==='MARK'){
      const mark=document.createElement('mark');mark.textContent=node.textContent;target.append(mark);
    }else target.append(document.createTextNode(node.textContent));
  }
}
async function loadEvents(){
 const id=++requestId;notice('Загрузка…');
 try{
  const q=el('search').value.trim(),status=el('status').value;
  const params=new URLSearchParams({q,limit:'20',offset:String(searchOffset)});
  if(status)params.set('status',status);
  const result=q?await request('/search?'+params):null;
  const items=result?result.results:await getEvents('',status);
  if(id!==requestId)return;
  el('search-pages').classList.toggle('hidden',!result);
  if(result){
   text('search-page',`${searchOffset+1}–${Math.min(searchOffset+20,result.total)} из ${result.total}`);
   if(!result.total)text('search-page','0 результатов');
   el('search-prev').disabled=searchOffset===0;
   el('search-next').disabled=searchOffset+20>=Math.min(result.total,10000);
  }
  const rows=el('event-rows');rows.replaceChildren();
  for(const item of items){
   const tr=document.createElement('tr'), title=document.createElement('td');
   highlighted(title,item.highlight?.title?.[0],item.title);
   if(result){
    const preview=document.createElement('small');preview.style.display='block';
    highlighted(preview,item.highlight?.description?.[0]||item.highlight?.venue_title?.[0]||item.highlight?.category_title?.[0],item.description||'');
    title.append(preview);
   }
   tr.append(title);
   for(const value of [new Date(item.starts_at).toLocaleString('ru-RU'),item.status,item.venue_title||String(item.venue_id)]){
    const td=document.createElement('td');td.textContent=value;tr.append(td);
   }
   const actions=document.createElement('td');actions.className='actions';
   if(session.user.role!=='viewer'&&item.status!=='completed')actions.append(makeButton('Завершить',async()=>{try{await patchEvent(item.id,{status:'completed'});await loadEvents()}catch(e){showError(e)}}));
   if(session.user.role==='manager')actions.append(makeButton('Удалить',async()=>{if(!confirm('Удалить мероприятие?'))return;try{await deleteEvent(item.id);await loadEvents()}catch(e){showError(e)}},'danger'));
   const summary = makeButton('Резюме', async () => {
    await showAi(summary, '/events/'+item.id+'/ai/summary');
   }, 'outline');
   actions.append(summary);
   tr.append(actions);rows.append(tr);
  }
  notice(result?`${result.total?'Найдено: '+result.total:'Ничего не найдено'} · ${result.engine==='postgres'?'PostgreSQL (упрощённый поиск)':'OpenSearch'} · ${result.took_ms} мс`:items.length?`Найдено мероприятий: ${items.length}`:'Мероприятия не найдены');
 }catch(e){if(id===requestId)showError(e)}
}
el('search-prev').addEventListener('click',()=>{searchOffset=Math.max(0,searchOffset-20);loadEvents()});
el('search-next').addEventListener('click',()=>{searchOffset+=20;loadEvents()});
async function loadLists(){const [venues,categories]=await Promise.all([getVenues(),getCategories()]);for(const [select,items] of [[el('venue_id'),venues],[el('category_id'),categories]]){select.replaceChildren();for(const item of items){const option=document.createElement('option');option.value=item.id;option.textContent=item.name;select.append(option)}}}
async function start(){showWorkspace();try{await request('/auth/me');await loadLists();await loadEvents()}catch(e){showError(e)}}
el('login-form').addEventListener('submit',async e=>{e.preventDefault();const button=e.target.querySelector('button');button.disabled=true;text('login-error','');try{await login(el('email').value,el('password').value);await start()}catch(err){text('login-error',err.message)}finally{button.disabled=false}});
el('logout').addEventListener('click',async()=>{try{await logout()}catch{clearSession()}showLogin()});
el('refresh').addEventListener('click',loadEvents);el('status').addEventListener('change',()=>{searchOffset=0;loadEvents()});
let searchTimer;el('search').addEventListener('input',()=>{clearTimeout(searchTimer);searchOffset=0;searchTimer=setTimeout(loadEvents,300)});
el('event-form').addEventListener('submit',async e=>{e.preventDefault();for(const n of document.querySelectorAll('[data-error]'))n.textContent='';const button=el('save');button.disabled=true;const data={title:el('title').value.trim(),venue_id:Number(el('venue_id').value),category_id:Number(el('category_id').value),starts_at:new Date(el('starts_at').value).toISOString(),ends_at:new Date(el('ends_at').value).toISOString(),status:el('event_status').value,ticket_price:Number(el('ticket_price').value),description:el('description').value||null};try{await createEvent(data);el('event-form').reset();notice('Мероприятие создано');await loadEvents()}catch(err){showError(err);for(const [key,msg] of Object.entries(err.errors||{})){const target=document.querySelector(`[data-error="${key}"]`);if(target)target.textContent=msg}}finally{button.disabled=false}});
window.addEventListener('session-expired',()=>showLogin('Сессия истекла. Войдите снова.'));
if(session.token&&session.user)start();else showLogin();

let aiRequestId=0;
async function showAi(button,path,payload){
 const id=++aiRequestId;
 button.disabled=true;
 text('ai-result','Подготовка ответа…');
 el('ai-sources').replaceChildren();
 try{
  const result=await request(path,{method:'POST',...(payload?{body:JSON.stringify(payload)}:{})});
  if(id!==aiRequestId)return;
  text('ai-result',result.text);
  for(const source of result.sources??[]){
   const item=document.createElement('li');
   item.textContent=`№${source.id} — ${source.title}`;
   el('ai-sources').append(item);
  }
 }catch(error){if(id===aiRequestId)text('ai-result',error.message);}
 finally{button.disabled=false;}
}
el('ai-ask').addEventListener('submit',event=>{
 event.preventDefault();
 showAi(event.submitter,'/ai/ask',{question:el('ai-question').value});
});
