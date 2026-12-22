export function normalizeRichLink(url) {
  url=url.trim();
  if(/^[A-Za-z0-9.!#$%&'*+\/=?^_`{|}~-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/.test(url))return 'mailto:'+url;
  if(/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?\.)+[A-Za-z]{2,}(?::[0-9]{1,5})?(?:[/?#][^\s<>"\x00-\x1f]*)?$/.test(url))return 'https://'+url;
  return url;
}
export const validRichLink = value => /^(?:https?:\/\/[^\s<>"\x00-\x1f]+|mailto:[^\s<>"\x00-\x1f]+|tel:[+\d ()-]+|#[a-z][\w-]*|\*\|(?:UNSUB|UPDATE_PROFILE|ARCHIVE|SURVEY:[a-f0-9]{64}|POLL:[a-f0-9]{64}:[0-9]{1,2})\|\*)$/i.test(value);

// Imported text can split a single visible link into adjacent formatted runs.
// A separate occurrence of the same URL elsewhere in the block stays independent.
function linkParts(link) {
  const parts=[link],href=link.getAttribute('href');
  const matches=node=>node?.matches?.('a[href]')&&node.getAttribute('href')===href&&node.textContent&&!node.querySelector('img');
  if(matches(link)){
    for(let node=link.previousSibling;matches(node);node=node.previousSibling)parts.unshift(node);
    for(let node=link.nextSibling;matches(node);node=node.nextSibling)parts.push(node);
  }
  return parts;
}

const closestLink=node=>(node?.nodeType===Node.ELEMENT_NODE?node:node?.parentElement)?.closest('a[href]');

export function createLinkDialog(dialog) {
  const input=dialog.querySelector('[name=url]'),remove=dialog.querySelector('#design-link-remove');
  let active=null;
  const finish=url=>{
    const current=active;
    active=null;
    dialog.close();
    current?.restore?.();
    if(url!==undefined)current?.apply(url);
  };
  dialog.addEventListener('close',()=>{if(active&&!dialog.open)finish();});
  input.form.addEventListener('submit',event=>{
    event.preventDefault();
    const url=normalizeRichLink(input.value);
    if(!validRichLink(url)){
      input.setCustomValidity('Use an HTTP, HTTPS, email, telephone, or anchor link.');
      input.reportValidity();
      return;
    }
    finish(url);
  });
  input.addEventListener('input',()=>input.setCustomValidity(''));
  input.addEventListener('keydown',event=>{
    if(event.key==='Enter'&&!event.isComposing){event.preventDefault();input.form.requestSubmit();}
  });
  remove.addEventListener('click',()=>finish(''));
  return ({url,image=false,apply,restore})=>{
    active={apply,restore};
    input.value=url||'';
    input.setCustomValidity('');
    remove.hidden=!url;
    dialog.querySelector('h2').textContent=image?(url?'Edit Image Link':'Add Image Link'):(url?'Edit Link':'Insert Link');
    dialog.querySelector('[type=submit]').textContent=url?'Update Link':'Insert';
    dialog.showModal();
    input.focus();
    input.select();
    input.scrollTop=0;
  };
}

export function mountRichLinks({rich,openLink,tool,edit,command,remember,getRange,getImage,textNodes,signal}) {
  const selectedLink=()=>{
    const image=getImage();
    if(image)return closestLink(image);
    const range=getRange();
    if(!range||!rich.contains(range.commonAncestorContainer))return null;
    const link=closestLink(range.commonAncestorContainer);
    if(link||range.collapsed)return link;
    // Selecting an entire link can place both range endpoints in its parent.
    const nodes=textNodes(range),first=closestLink(nodes[0]);
    if(!first)return null;
    const parts=linkParts(first);
    return nodes.every(node=>parts.includes(closestLink(node)))?first:null;
  };

  const apply=(target,url)=>{
    if(!target)return command('createLink',url);
    if(!rich.contains(target)||target.getAttribute('href')===url)return;
    edit(()=>{
      for(const part of linkParts(target)){
        if(url)part.setAttribute('href',url);
        else if(part.hasAttribute('style')||part.id){
          const span=document.createElement('span');
          if(part.id)span.id=part.id;
          span.style.cssText=part.style.cssText;
          span.append(...part.childNodes);
          part.replaceWith(span);
        }else part.replaceWith(...part.childNodes);
      }
    },{restoreSelection:false});
  };

  const open=link=>{
    // Focusing the URL field can reset the caret to the start of the block.
    const saved=getRange()?.cloneRange();
    openLink?.({url:link?.getAttribute('href'),image:!!link?.querySelector('img'),apply:url=>apply(link,url),restore(){
      if(!saved||signal.aborted)return;
      rich.focus({preventScroll:true});
      const selection=window.getSelection();
      selection.removeAllRanges();
      selection.addRange(saved);
      remember();
    }});
  };
  const editImage=image=>{
    const link=image.closest('a');
    if(link)return open(link);
    openLink?.({image:true,apply:url=>edit(()=>{
      const anchor=document.createElement('a');
      anchor.setAttribute('href',url);
      image.replaceWith(anchor);
      anchor.append(image);
    },{restoreSelection:false})});
  };
  const openSelection=()=>{
    remember();
    const image=getImage();
    if(image)editImage(image);
    else open(selectedLink());
  };
  const insert=tool('Insert Link','',openSelection,'link');
  tool('Remove Link','',()=>{
    remember();
    const link=selectedLink();
    if(link)apply(link,null);
    else if(!getImage())command('unlink');
  },'unlink');
  rich.addEventListener('keydown',event=>{
    if((event.ctrlKey||event.metaKey)&&event.key.toLowerCase()==='k'){
      event.preventDefault();
      openSelection();
    }
  },{signal});
  rich.addEventListener('click',event=>{
    const link=closestLink(event.target);
    if(!link)return;
    event.preventDefault();
    if(event.target.closest('img'))return;
    if(event.pointerType!=='touch'&&!window.getSelection()?.isCollapsed)return;
    open(link);
  },{signal});
  return {
    editImage,
    reflectSelection(){
      const label=selectedLink()?'Edit Link':'Insert Link';
      if(insert.title!==label){insert.title=label;insert.setAttribute('aria-label',label);}
    },
    editLinkAt(index){
      const link=rich.querySelectorAll('a[href]')[index];
      if(link)open(link);
    }
  };
}

// Keep the preview outside contenteditable so inspecting a link never edits a draft.
export function wireLinkPreview() {
  const preview=document.createElement('div'),destination=document.createElement('bdi'),hint=document.createElement('small');
  preview.className='designer-link-preview';
  preview.setAttribute('role','tooltip');
  destination.dir='ltr';
  preview.append(destination,hint);
  preview.hidden=true;
  document.body.append(preview);
  let hovered=null;
  const hide=()=>{preview.hidden=true;hovered=null;};
  function show(target,keyboard=false){
    const link=target?.closest('#email-canvas img[data-image-link], #email-canvas [data-email-text] a[href], .designer-rich-text a[href]');
    if(!link)return hide();
    const anchor=target.matches('img')?target:link;
    hovered=keyboard?null:anchor;
    destination.textContent=link.dataset.imageLink||link.getAttribute('href');
    if(keyboard)hint.textContent=link.closest('#email-canvas')?'Press Enter to edit link':'Edit Link · Ctrl or ⌘ + K';
    else hint.textContent=anchor.matches('.designer-rich-text img')?'Select image to edit link':'Click to edit link';
    preview.hidden=false;
    const rect=anchor.getBoundingClientRect(),gap=8;
    const left=Math.max(12,Math.min(rect.left,innerWidth-preview.offsetWidth-12));
    const top=rect.bottom+gap+preview.offsetHeight<=innerHeight?rect.bottom+gap:rect.top-preview.offsetHeight-gap;
    preview.style.left=left+'px';
    preview.style.top=Math.max(8,top)+'px';
  }
  document.addEventListener('pointerover',event=>{
    if(event.pointerType!=='touch')show(event.target);
  });
  document.addEventListener('pointerout',event=>{
    if(!event.relatedTarget)hide();
  });
  document.addEventListener('focusin',event=>show(event.target,true));
  document.addEventListener('keyup',event=>{
    if(event.target.matches('.designer-rich-text')&&/^(Arrow|Home|End)/.test(event.key))show(closestLink(window.getSelection()?.focusNode),true);
  });
  document.addEventListener('keydown',hide);
  document.addEventListener('pointerdown',hide);
  document.addEventListener('scroll',()=>{
    if(!preview.hidden){
      if(hovered?.matches(':hover'))show(hovered);
      else hide();
    }
  },true);
  window.addEventListener('resize',hide);
}
