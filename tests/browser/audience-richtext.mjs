import {mountRichText,cleanRichHtml,setRichContent} from '../../src/assets/js/audience-designer-richtext.mjs';

const host=document.querySelector('#fixture'),result=document.querySelector('#result');
const el=(tag,text,cls)=>{const node=document.createElement(tag);if(text!==undefined)node.textContent=text;if(cls)node.className=cls;return node;};
const button=(text,action)=>{const node=el('button',text);node.type='button';node.onclick=action;return node;};
let editorTools;
document.querySelector('#run').onclick=async()=>{
  editorTools?.dispose();host.replaceChildren();let checks=0,changes=0;
  const expect=(ok,message)=>{if(!ok)throw new Error(message);checks++;result.textContent=`Running: ${checks} checks passed — ${message}`;};
  const links=document.createElement('div');links.innerHTML=cleanRichHtml('<a href="http://legacy.example.org/news">HTTP</a><a href="www.example.org">Domain</a><a href="person@example.org">Email</a><a href="javascript:alert(1)">Invalid</a><a href="">Missing</a>');
  expect(links.children[0].getAttribute('href')==='http://legacy.example.org/news','HTTP links survive rich-text paste');
  expect(links.children[1].getAttribute('href')==='https://www.example.org'&&links.children[2].getAttribute('href')==='mailto:person@example.org','Domain and email links are normalized');
  expect(!links.children[3].hasAttribute('href')&&!links.children[4].hasAttribute('href')&&links.children.length===5,'Invalid links remain identifiable without active destinations');
  const block={html:'<p>Alpha <strong>Bravo</strong> Charlie Delta</p><p>Echo Foxtrot</p><p><span style="color:rgb(48,97,181)">Saved blue</span></p><p><span style="font-family:Georgia">Serif selection</span> <span style="font-family:Tahoma">Fallback selection</span></p>',text:''};
  editorTools=mountRichText({host,block,makeButton:button,makeElement:el,history:()=>{},changed:()=>changes++,renderCanvas:()=>{},mergeTags:{FNAME:'First Name'},openImage:()=>{},fonts:{Arial:'Arial',Georgia:'Georgia',Tahoma:'Tahoma','MOEDBrandFont,Tahoma':'Ubuntu Light (Brand Kit)'}});
  const rich=host.querySelector('.designer-rich-text');
  const find=(label)=>host.querySelector(`[aria-label="${label}"]`)||document.querySelector(`[aria-label="${label}"]`);
  // Selectionchange is dispatched explicitly; background-tab timer throttling
  // must not add a minute to every synthetic selection in Safari.
  const select=async(word)=>{
    rich.focus();const walker=document.createTreeWalker(rich,NodeFilter.SHOW_TEXT);let node;
    while((node=walker.nextNode())){const offset=node.textContent.indexOf(word);if(offset<0)continue;const range=document.createRange();range.setStart(node,offset);range.setEnd(node,offset+word.length);const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range);document.dispatchEvent(new Event('selectionchange'));await Promise.resolve();return node.parentElement;}
    throw new Error('Text missing: '+word);
  };
  const style=async(word,key)=>getComputedStyle(await select(word))[key];
  const pick=(color,highlight=false)=>{find(highlight?'Selected text highlight':'Selected text color').click();const dialog=document.querySelector('.audience-color-studio[open]'),hex=dialog.querySelector('.color-studio-hex');hex.value=color;hex.dispatchEvent(new Event('input'));dialog.querySelector('.color-studio-apply').click();};
  try{
    const serif=await select('Serif selection'),selectedFont=getComputedStyle(serif).fontFamily;
    find('Selected text color').click();const fontPreview=document.querySelector('.audience-color-studio[open]');
    expect(getComputedStyle(fontPreview.querySelector('.color-studio-preview-text')).fontFamily===selectedFont,'Color preview uses the selected text font');fontPreview.querySelector('.color-studio-close').click();
    host.style.width='320px';
    const clearStyles=find('Clear Styles'),undoBox=find('Undo Text Change').getBoundingClientRect(),redoBox=find('Redo Text Change').getBoundingClientRect();
    expect(clearStyles.scrollWidth<=clearStyles.clientWidth+1,'Clear label fits its button');
    expect(clearStyles.textContent==='Clear'&&!!clearStyles.querySelector('svg')&&clearStyles.title==='Clear Styles','Clear has an eraser icon and Clear styles tooltip');
    expect(Math.abs(undoBox.top-redoBox.top)<1&&redoBox.left>undoBox.left,'Undo and Redo remain beside one another when the toolbar wraps');host.style.width='790px';
    const boldBox=find('Bold Selection').getBoundingClientRect(),strikeBox=find('Strikethrough').getBoundingClientRect();expect(Math.abs(boldBox.top-strikeBox.top)<4,'Compact toolbar keeps Strikethrough on the first line');host.style.width='';
    const font=find('Selected Text Font');
    const selectRange=(start,end=start)=>{start.closest('.designer-rich-text').focus();const range=document.createRange();range.setStart(start,0);range.setEnd(end,end.childNodes.length);const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range);document.dispatchEvent(new Event('selectionchange'));};
    await select('Alpha');expect(font.value==='Arial','Font field reflects the inherited system font');
    selectRange(rich.querySelector('p'));expect(font.value==='Arial','Nested bold text does not make a uniform font selection mixed');
    await select('Serif selection');expect(font.value==='Georgia','Font field reflects an inline font');
    const mixed=(await select('Fallback selection')).parentElement;selectRange(mixed);expect(font.value===''&&font.options[0].textContent==='Mixed Fonts','Selections containing different fonts are labeled Mixed fonts');
    rich.style.fontFamily='MOEDBrandFont,Tahoma';
    selectRange(rich.querySelector('p'),rich.querySelectorAll('p')[1]);expect(font.value==='MOEDBrandFont,Tahoma'&&font.selectedOptions[0].textContent==='Ubuntu Light (Brand Kit)','Multiple paragraphs inherit the uploaded Brand Kit font in the toolbar');
    font.focus();expect(font.value==='MOEDBrandFont,Tahoma','Focusing the font field retains the selected text font');
    rich.style.fontFamily='"Helvetica Neue",sans-serif';await select('Echo');expect(font.selectedOptions[0].textContent==='Helvetica Neue','Existing fonts outside the standard menu still display their name');
    rich.style.fontFamily='Arial';await select('Alpha');expect(changes===0,'Reading selection fonts never changes the saved content');
    font.value='Georgia';font.dispatchEvent(new Event('change'));expect(font.value==='Georgia','Applying a font updates the font field');
    find('Undo Text Change').click();await select('Alpha');expect(font.value==='Arial','Undo restores the font field with the text');
    expect(await style('Saved blue','color')==='rgb(48, 97, 181)','Saved color renders in editor under strict CSP');
    const canvas=document.createElement('div');host.append(canvas);setRichContent(canvas,block.html);expect(getComputedStyle(canvas.querySelector('span')).color===getComputedStyle(rich.querySelector('span')).color,'Canvas and editor restore identical saved colors');canvas.remove();
    await select('Alpha');pick('#FF0000');expect(await style('Alpha','color')==='rgb(255, 0, 0)','First text color');
    await select('Bravo');pick('#0000FF');expect(await style('Bravo','color')==='rgb(0, 0, 255)','Second text selection color');
    await select('Charlie');pick('#008000');expect(await style('Charlie','color')==='rgb(0, 128, 0)','Third text selection color');
    await select('Delta');pick('#008000');expect(await style('Delta','color')==='rgb(0, 128, 0)','Same swatch applies to another selection');
    await select('Bravo');pick('#FFFF00',true);expect(await style('Bravo','backgroundColor')==='rgb(255, 255, 0)','Highlight selected text');
    await select('Charlie');pick('#00FFFF',true);expect(await style('Charlie','backgroundColor')==='rgb(0, 255, 255)','Repeated highlight on new text');
    expect(await style('Alpha','color')==='rgb(255, 0, 0)','Later colors leave first selection unchanged');
    await select('Bravo');find('Selected text color').click();document.querySelector('.audience-color-studio[open] .color-studio-automatic').click();expect(await style('Bravo','color')==='rgb(36, 41, 45)','Automatic restores inherited text color');
    expect(await style('Bravo','fontWeight')==='700','Automatic keeps bold formatting');
    await select('Charlie');find('Selected text highlight').click();document.querySelector('.audience-color-studio[open] .color-studio-automatic').click();expect(await style('Charlie','backgroundColor')==='rgba(0, 0, 0, 0)','No color removes highlight');
    const custom=value=>{find('Selected text color').click();const dialog=document.querySelector('.audience-color-studio[open]');dialog.querySelector('.color-studio-hex').value=value;dialog.querySelector('.color-studio-apply').click();return dialog;};
    await select('Echo');const customDialog=custom('#123456');
    expect(!customDialog.open&&document.activeElement===rich,'Custom choice closes the dialog and returns to text');expect(await style('Echo','color')==='rgb(18, 52, 86)','Custom color applies');
    await select('Foxtrot');custom('654321');expect(await style('Foxtrot','color')==='rgb(101, 67, 33)','Reopened custom picker follows next selection');expect(await style('Echo','color')==='rgb(18, 52, 86)','Next color choice leaves previous selection unchanged');
    expect(!host.querySelector('input[type=color]'),'Text colors never open a native system picker');
    find('Selected text color').click();const staged=document.querySelector('.audience-color-studio[open]');const colorInput=staged.querySelector('.color-studio-hex');colorInput.value='#ff0000';colorInput.dispatchEvent(new Event('input'));
    expect(await style('Foxtrot','color')==='rgb(101, 67, 33)','Previewing a new color waits for Apply');
    staged.querySelector('.color-studio-footer button:not(.primary):not(.color-studio-automatic)').click();expect(await style('Foxtrot','color')==='rgb(101, 67, 33)','Cancel preserves existing formatting');
    expect(!!staged.querySelector('.color-studio-dropper'),'Custom dropper is available without the native browser API');
    await select('Alpha');const size=find('Selected Text Size');size.value='35';size.dispatchEvent(new Event('change'));expect(await style('Alpha','fontSize')==='35px','Exact pixel font size');
    expect(await style('Alpha','color')==='rgb(255, 0, 0)','Font-size command keeps the selected text color under CSP');
    find('Bold Selection').click();expect(await style('Alpha','color')==='rgb(255, 0, 0)','Bold command keeps existing color visible');find('Undo Text Change').click();
    find('Undo Text Change').click();expect(await style('Alpha','fontSize')==='16px','Undo restores prior font size');find('Redo Text Change').click();expect(await style('Alpha','fontSize')==='35px','Redo restores size');
    for(const label of ['Insert Link','Remove Link','Insert Image from Content Studio','Numbered List','Bulleted List','Paste as Plain Text','Paste from Rich Text Editor','Clear Styles','Edit Text HTML Source','Insert Horizontal Line','Insert Anchor','Insert Merge Tag','Left to Right Text','Right to Left Text','Align left','Align center','Align right','Justify text','Undo Text Change','Redo Text Change'])expect(!!find(label),'Toolbar tool exists: '+label);
    await select('Echo');find('Insert Anchor').click();find('Anchor Name').value='details';host.querySelector('dialog[open] form').requestSubmit();expect(!!rich.querySelector('span#details'),'Anchor inserted');
    await select('Foxtrot');find('Paste as Plain Text').click();find('Paste Plain Text').value='<strong>plain text</strong>';host.querySelector('dialog[open] form').requestSubmit();expect(rich.textContent.includes('<strong>plain text</strong>'),'Plain paste inserts literal text');
    await select('Delta');find('Paste from Rich Text Editor').click();find('Paste Formatted Text').innerHTML='<p><em>Formatted</em><script>bad()</script><span onclick="bad()"> safe</span></p>';host.querySelector('dialog[open] form').requestSubmit();expect(!!rich.querySelector('em')&&!rich.innerHTML.includes('<script')&&!rich.innerHTML.includes('onclick'),'Rich paste keeps formatting and sanitizes content');
    const saved=cleanRichHtml(block.html);expect(saved.includes('#details')===false&&saved.includes('id="details"')&&saved.includes('35px'),'Save retains anchor and exact font size');
    expect(changes>10,'Edits update the design model');
    const imageCanvas=document.createElement('canvas');imageCanvas.width=240;imageCanvas.height=120;const context=imageCanvas.getContext('2d');context.fillStyle='#007c89';context.fillRect(0,0,240,120);context.fillStyle='#ffdf6b';context.fillRect(10,10,100,100);
    const imageData=imageCanvas.toDataURL('image/png');
    find('Edit Text HTML Source').click();const source=find('Text HTML Source');source.value=`<p><a href="https://example.test/photo"><img src="${imageData}" alt="Wrapping image" width="180"></a>${'Text flows alongside the image. '.repeat(24)}</p><p>Move the picture into this paragraph.</p>`;source.dispatchEvent(new Event('input'));find('Edit Text HTML Source').click();
    const image=rich.querySelector('img');await image.decode();image.click();
    expect(!find('Image Layout').hidden,'Image click shows layout tools');
    const imageWidth=find('Image Width (Px)');imageWidth.focus();imageWidth.value='160';imageWidth.dispatchEvent(new Event('input'));expect(document.activeElement===imageWidth,'Width editing keeps input focus');imageWidth.dispatchEvent(new Event('change'));
    expect(image.width===160&&image.getBoundingClientRect().height===80,'Width adjustment preserves image proportions');
    find('Wrap Left Image').click();expect(image.getAttribute('align')==='left'&&image.style.float==='left'&&image.style.marginRight==='12px','Left alignment wraps with text spacing');
    const wrapRange=document.createRange();wrapRange.setStart(rich.querySelector('p').lastChild,0);wrapRange.setEnd(rich.querySelector('p').lastChild,4);
    expect(wrapRange.getBoundingClientRect().left>=image.getBoundingClientRect().right,'Text flows beside left image');
    find('Wrap Right Image').click();expect(image.getAttribute('align')==='right'&&image.style.float==='right'&&image.style.marginLeft==='12px','Right alignment wraps with text spacing');
    find('Image Inline Without Wrapping').click();expect(!image.hasAttribute('align')&&!image.style.float,'Inline removes wrapping');
    find('Resize Image').dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowRight',bubbles:true}));expect(image.width===170,'Accessible resize handle adjusts width');
    find('Wrap Left Image').click();
    const target=rich.querySelectorAll('p')[1].firstChild;target.parentElement.scrollIntoView({block:'nearest'});const targetRange=document.createRange();targetRange.setStart(target,5);targetRange.setEnd(target,6);const targetRect=targetRange.getBoundingClientRect();
    const transfer=new DataTransfer();image.dispatchEvent(new DragEvent('dragstart',{bubbles:true,dataTransfer:transfer}));rich.dispatchEvent(new DragEvent('drop',{bubbles:true,cancelable:true,dataTransfer:transfer,clientX:targetRect.left+1,clientY:targetRect.top+5}));
    expect(rich.querySelectorAll('p')[1].contains(image)&&rich.querySelectorAll('img').length===1,'Dragging moves image to another text position without duplication');
    expect(image.parentElement.tagName==='A'&&image.parentElement.href==='https://example.test/photo','Moving linked image preserves its link');
    expect(block.html.includes('width="170"')&&block.html.includes('align="left"'),'Image dimensions and wrapping reach saved model');
    const savedImage=cleanRichHtml(block.html);expect(savedImage.includes('width="170"')&&savedImage.includes('float: left')&&!savedImage.includes('designer-rich-image'),'Reload sanitizer retains layout without editor controls');
    find('Undo Text Change').click();expect(!!rich.querySelector('p img'),'Image movement supports undo');find('Redo Text Change').click();expect(!!rich.querySelectorAll('p')[1].querySelector('img'),'Image movement supports redo');
    const malicious=cleanRichHtml(`<img src="${imageData}" width="9999" align="right" style="position:fixed;top:0;width:expression(bad());background:url(https://tracker.test)">`);expect(!/9999|position|expression|tracker/.test(malicious)&&malicious.includes('align="right"'),'Image layout keeps unsafe CSS and excessive dimensions out');
    editorTools.dispose();host.replaceChildren();
    const plain={text:'First line\nSecond line\n\nFourth line',html:''};
    editorTools=mountRichText({host,block:plain,makeButton:button,makeElement:el,history:()=>{},changed:()=>{},renderCanvas:()=>{},mergeTags:{},openImage:()=>{}});
    const plainEditor=host.querySelector('.designer-rich-text');expect(plainEditor.querySelectorAll('br').length===3,'Plain-text line breaks survive entry into rich editing');expect(plain.html==='','Opening text does not change the saved design');
    const mountFormat=block=>{
      editorTools.dispose();host.replaceChildren();
      editorTools=mountRichText({host,block,makeButton:button,makeElement:el,history:()=>{},changed:()=>{},renderCanvas:()=>{},mergeTags:{},openImage:()=>{}});
      const editor=host.querySelector('.designer-rich-text');editor.style.fontSize='30px';editor.style.fontWeight='normal';return editor;
    };
    const selectText=(editor,word)=>{
      editor.focus();const walker=document.createTreeWalker(editor,NodeFilter.SHOW_TEXT);let node;
      while((node=walker.nextNode())){const start=node.textContent.indexOf(word);if(start<0)continue;const range=document.createRange();range.setStart(node,start);range.setEnd(node,start+word.length);const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range);document.dispatchEvent(new Event('selectionchange'));return node;}
      throw Error('Formatting text missing: '+word);
    };
    const original='<p>Meet <strong>our</strong> <a href="https://example.org/book">new book</a> today.</p><p>Next line</p>';
    const quoted={type:'text',html:original};
    const quoteEditor=mountFormat(quoted),quotes=find('Wrap Selection in Curly Quotes');
    expect(quotes.disabled,'Curly quotes require selected text');
    for(const width of [320,790]){
      host.style.width=width+'px';
      expect(Math.abs(quotes.getBoundingClientRect().top-find('Bold Selection').getBoundingClientRect().top)<4,'Curly quotes stay in the first row at '+width+'px');
    }
    host.style.width='';
    selectText(quoteEditor,' ');expect(quotes.disabled,'Whitespace alone cannot be quoted');
    selectText(quoteEditor,'new book');quotes.click();
    expect(quoted.html===original.replace('new book','“new book”')&&quoted.text.includes('“new book”'),'Quotes preserve the link and update HTML and plain text');
    expect(window.getSelection().toString()==='new book','The original phrase remains selected between the marks');
    find('Undo Text Change').click();
    expect(quoted.html===original&&quotes.disabled,'One undo removes both quotes and clears the selection');
    find('Redo Text Change').click();
    expect(quoted.html.includes('“new book”'),'One redo restores both marks');
    find('Undo Text Change').click();
    const phrase=document.createRange(),paragraph=quoteEditor.firstChild;
    phrase.setStart(paragraph.firstChild,4);phrase.setEnd(paragraph.lastChild,1);
    window.getSelection().removeAllRanges();window.getSelection().addRange(phrase);document.dispatchEvent(new Event('selectionchange'));
    quotes.click();
    expect(quoted.html===original.replace('our','“our').replace('new book','new book”'),'Mixed formatting survives with neighboring spaces outside the quotes');
    find('Undo Text Change').click();
    selectRange(quoteEditor.firstChild,quoteEditor.lastChild);quotes.click();
    expect(quoted.html===original.replace('Meet','“Meet').replace('line','line”'),'A multi-paragraph selection receives one pair and keeps its structure');
    find('Edit Text HTML Source').click();expect(quotes.disabled,'Source mode disables curly quotes');
    find('Edit Text HTML Source').click();expect(quotes.disabled,'Closing source mode requires a new selection');
    for(const [tag,size]of [['h1',32],['h2',28],['h3',24],['h4',20]]){
      const heading={type:'heading',headingLevel:1,text:'Saved heading',html:'<p><span style="font-size:30px;font-weight:normal">Saved heading</span></p>'};
      let editor=mountFormat(heading);selectText(editor,'Saved heading');find('Formatting Style').value=tag;find('Formatting Style').dispatchEvent(new Event('change'));
      let text=selectText(editor,'Saved heading'),style=getComputedStyle(text.parentElement);
      expect(style.fontSize===size+'px'&&parseFloat(style.fontWeight)>=600&&find('Selected Text Size').value===String(size),tag+' changes size and weight despite earlier inline formatting');
      expect(find('Formatting Style').value===tag&&heading.headingLevel===Number(tag[1]),tag+' keeps its toolbar choice and heading metadata');
      const saved=JSON.parse(JSON.stringify(heading));editor=mountFormat(saved);
      expect(find('Formatting Style').value===tag,tag+' is restored before focusing the reopened editor');
      text=selectText(editor,'Saved heading');style=getComputedStyle(text.parentElement);
      expect(style.fontSize===size+'px'&&parseFloat(style.fontWeight)>=600&&find('Selected Text Size').value===String(size),tag+' appearance survives save and reopen');
    }
    const heading={type:'heading',headingLevel:1,text:'Headline',html:''};let editor=mountFormat(heading);
    expect(find('Formatting Style').value==='h1'&&heading.html==='','A plain heading block opens as Heading 1 without modifying its content');
    selectText(editor,'Headline');find('Formatting Style').value='h4';find('Formatting Style').dispatchEvent(new Event('change'));
    find('Undo Text Change').click();expect(find('Formatting Style').value==='h1'&&heading.headingLevel===1,'Undo restores heading level and toolbar together');
    find('Redo Text Change').click();expect(find('Formatting Style').value==='h4'&&heading.headingLevel===4,'Redo restores heading level and toolbar together');
    const weight={type:'text',text:'Alpha Beta',html:'<p><span style="font-weight:normal">Alpha</span> Beta</p>'};editor=mountFormat(weight);
    selectText(editor,'Alpha');find('Bold Selection').click();
    expect(parseFloat(getComputedStyle(selectText(editor,'Alpha').parentElement).fontWeight)>=600,'Bold applies to selected text with an explicit normal weight');
    expect(parseFloat(getComputedStyle(selectText(editor,'Beta').parentElement).fontWeight)<600,'Bold leaves unselected neighboring text unchanged');
    selectText(editor,'Alpha');find('Bold Selection').click();expect(parseFloat(getComputedStyle(selectText(editor,'Alpha').parentElement).fontWeight)<600,'Bold toggles the same selection back to normal');
    find('Undo Text Change').click();expect(parseFloat(getComputedStyle(selectText(editor,'Alpha').parentElement).fontWeight)>=600,'Text undo restores bold');
    editor=mountFormat(JSON.parse(JSON.stringify(weight)));expect(parseFloat(getComputedStyle(selectText(editor,'Alpha').parentElement).fontWeight)>=600,'Bold survives save and reopen');
    for(const width of [900,700,430,320]){
      host.style.width=width+'px';const controls=[...host.querySelectorAll('.designer-rich-alignment button')],top=controls[0].getBoundingClientRect().top;
      expect(controls.length===4&&controls.every(node=>Math.abs(node.getBoundingClientRect().top-top)<1),'All alignment controls share one line at '+width+'px');
    }
    host.style.width='';
    result.textContent=`PASS: ${checks} browser checks`;result.dataset.status='passed';
  }catch(error){result.textContent=`FAIL after ${checks} checks: ${error.message}`;result.dataset.status='failed';throw error;}
};
