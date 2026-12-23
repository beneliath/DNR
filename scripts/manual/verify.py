#!/usr/bin/env python3
"""Check the delivered PDF's actual page targets, outline, text and figures."""
import hashlib, importlib.util, json, re
import pdfplumber
from pathlib import Path
from subprocess import run
from tempfile import TemporaryDirectory
from pypdf import PdfReader
from PIL import Image
from guide_quality import DPI, check_capture

ROOT=Path(__file__).resolve().parents[2]
pdf_path=ROOT/'output/pdf/moed-comprehensive-user-manual.pdf'
reader=PdfReader(pdf_path)
report=json.loads((ROOT/'docs/user-manual/build-report.json').read_text())
shots=json.loads((ROOT/'docs/user-manual/screenshots.json').read_text())
assert report['screenshot_quality']['source_capture_dpi'] == DPI
assert report['screenshot_quality']['minimum_effective_dpi'] == DPI
pages=reader.pages
page_ids={p.indirect_reference.idnum:n for n,p in enumerate(pages)}
assert len(pages)==report['pages']
texts=[p.extract_text() or '' for p in pages]
for number in range(1,15):
    idx=report['destinations']['chapter-'+str(number)]-1
    assert f'CHAPTER {number:02}' in texts[idx], ('Wrong chapter target',number,idx)
links=0
for n,page in enumerate(pages):
    for ref in page.get('/Annots',[]):
        ann=ref.get_object()
        if ann.get('/Subtype')!='/Link':continue
        links+=1
        dest=ann.get('/Dest')
        if dest is None:
            action=ann.get('/A',{})
            assert action.get('/S')=='/GoTo',('External/unexpected PDF action',n,action)
            dest=action.get('/D')
        assert isinstance(dest,list),('Unresolved destination',n,dest)
        assert dest[0].idnum in page_ids,('Destination outside PDF',n,dest)
        x0,y0,x1,y1=map(float,ann['/Rect'])
        assert -1<=x0<=x1<=613 and -1<=y0<=y1<=793,('Link outside page',n,ann['/Rect'])
outline_count=0
def check_outline(entries):
    global outline_count
    for item in entries:
        if isinstance(item,list):check_outline(item)
        else:
            number=reader.get_destination_page_number(item)
            assert 0<=number<len(pages)
            outline_count+=1
check_outline(reader.outline)
figure_pages={}
with TemporaryDirectory(prefix='manual-pixels-',dir=ROOT/'tmp/pdfs') as image_dir:
    run(['pdfimages','-png','-p',str(pdf_path),str(Path(image_dir)/'figure')],check=True)
    for number,shot in enumerate(shots,1):
        index=report['destinations']['shot-'+shot['id']]-1
        figure_pages[index+1]=shot
        images=pages[index].images
        assert len(images)==1,('Expected one screenshot',shot['id'])
        source_path=ROOT/'docs/user-manual'/shot['file']
        with Image.open(source_path) as source:
            check_capture(shot, source, source_path)
            expected=source.convert('RGB')
            if 'crop' in shot:
                x,y,w,h=shot['crop'];expected=expected.crop((x,y,x+w,y+h))
            else:x=y=0
            for omitted in shot.get('omitted_regions',[]):
                ox,oy,ow,oh=omitted['box'];expected.paste(omitted['fill'],(ox-x,oy-y,ox+ow-x,oy+oh-y))
            extracted=list(Path(image_dir).glob(f'figure-{index+1:03d}-*.png'))
            assert len(extracted)==1,('Expected one extracted screenshot',shot['id'])
            with Image.open(extracted[0]) as image:
                embedded=image.convert('RGB')
            assert embedded.size==expected.size,('Screenshot was resampled',shot['id'])
            assert hashlib.sha256(embedded.tobytes()).digest()==hashlib.sha256(expected.tobytes()).digest(),('Screenshot pixels changed',shot['id'])
        for ref in pages[index]['/Resources']['/XObject'].values():
            obj=ref.get_object()
            if obj.get('/Subtype')=='/Image':
                filters=obj.get('/Filter',[])
                if isinstance(filters,str):filters=[filters]
                assert '/FlateDecode' in filters and '/DCTDecode' not in filters,('Screenshot compression is lossy',shot['id'])
        assert 'Figure ' in texts[index],('Figure caption missing',shot['id'])
        assert report['destinations']['end-shot-'+shot['id']]==index+1,('Split walkthrough',shot['id'])
all_text='\n'.join(texts)
assert 'Archiving an engagement or inquiry also hides its tasks' in ' '.join(all_text.split())
for expected in ['Delete an ai coach Request', 'Drop PDF here', 'Drop PowerPoint here', 'Retry loading weeks', 'first week', 'Select records for permanent deletion', 'Delete inactive users individually or in a group', 'Use Enter without losing your place', 'DELETE USERS', 'DELETE USER', 'Select all on this page', 'Amber Deactivate', 'current unlock deadline', 'Removal pending', 'PPT Slidedeck', 'Download PPT Slidedeck', 'Copy link', 'Due tomorrow', 'Backups include uploaded files', 'Archive a finished inquiry','Restore Inquiry','Archive tasks without changing their status','Restore task','Lock Admin Actions','Mail Ingestion','Historical mailbox review','Daily Digest delivery days','Reset Network Traffic Statistics','Compare Remote Network Performance','Complete Task?','Automatically locks in','Last backup created','Birthdays','Change Recovery Email','Reset All Presentation Statistics','Closeout','Mattermost','Retry Failed Deliveries','PRUNE','Topic finder','Manage Email Templates','Archive and Restore','Delete and Access','Speaker names','Changing templates keeps your speaker selection']:
    assert expected.casefold() in ' '.join(all_text.split()).casefold(),('Missing required topic',expected)
for expected in [
    'Archive or Delete a Presentation', 'Delete Permanently', 'Archive Instead', 'Restore Archived Presentations', 'Reset Link Statistics', 'Add 5 Minutes', 'Create a Task to Review the Reply', 'Note to the Bookkeeper', 'Select All Available', '18 MB', '25 MB', 'Financial Revision History', '90 days', 'Learn with ai coach', 'Follow an Interactive Walkthrough',
    'Manage the Coach Conversation', 'Rate an Answer and Report a Missing Control',
    'Review ai coach Requests', 'Turn Coach Feedback into Verified Improvements',
    'Clear the ai coach Request Log', 'ai coach Is Slow or Cannot Answer',
    'The Coach Names a Control I Cannot See',
    'The Coach Answer Is Wrong or Does Not Fit My Question',
    'New conversation', 'Stop answer', 'Feedback review queue',
    'Needs revalidation', '500 MB', '600 MB total',
]:
    assert expected.casefold() in ' '.join(all_text.split()).casefold(), ('Missing new feature guidance', expected)
for forbidden in ['Genesis 49:9,10','Revelation 5:5','Do you see Him?','ASCII art cat','Lorem ipsum','TODO:','Traceback','Fatal error','Undefined variable', 'Speakers remain available permanently and cannot be archived or deleted.', 'Speaker profiles are permanent; update an existing profile', 'Some account lifecycle actions consume the unlock earlier.']:
    assert forbidden not in all_text,('Unexpected placeholder/error',forbidden)
# Double braces are now intentional, documented template fields. Reject unknown tokens.
allowed_fields={'event_name','organization_name','event_dates','event_start_date','event_end_date','event_location','speaker_names','presentation_schedule'}
for field in re.findall(r'\{\{(.*?)\}\}',all_text,re.S):
    assert field.strip() in allowed_fields,('Unexpected template field',field)
assert '{{event_name}}' in all_text
assert links>300
assert len(shots)>=50
assert report['destinations']['__total__']==len(pages)
for index,text in enumerate(texts[1:],2):
    assert f'{index} / {len(pages)}' in text,('Missing total-page footer',index)
    if index<len(pages):assert 'Next >' in text,('Missing next-page navigation',index)
readme=(ROOT/'README.md').read_bytes()
assert reader.attachments['README.md']==[readme], 'Embedded README differs from current source'
assert report['readme_appendix']['sha256']==hashlib.sha256(readme).hexdigest()
spec=importlib.util.spec_from_file_location('manual_build',ROOT/'scripts/manual/build.py')
manual=importlib.util.module_from_spec(spec);spec.loader.exec_module(manual)
assert report['version']==manual.VERSION, 'Guide version differs from the release'
assert report['edition_date']==manual.EDITION_DATE, 'Guide edition date differs from the source'
assert f'Application version {manual.VERSION}' in texts[0], 'Cover release version is stale'
assert manual.EDITION_DATE in texts[0], 'Cover edition date is stale'
assert manual.VERSION in reader.metadata.subject and manual.EDITION_DATE in reader.metadata.subject, 'PDF metadata is stale'
assert report['edition_scope']==f'Application release {manual.VERSION}', 'Guide release scope is stale'
for destination, expected in [
    ('how-to-use', f'at application version {manual.VERSION}'),
    ('edition-notes', f'Application version: MOED / DNR {manual.VERSION}.'),
    ('appendix-readme', f'Complete README for application source {manual.VERSION}'),
]:
    text=' '.join(texts[report['destinations'][destination]-1].split())
    assert expected in text, ('Guide application version is stale', destination)
assert 'local changes since' not in all_text.lower(), 'Guide still describes a draft edition'
# pypdf may put the running header on one line or separate its three labels.
appendix_header=re.compile(r'\nMOED\s+Appendix A - README\.md\s+Contents\s+\|\s+Topic finder\b')
appendix_text='\n'.join(appendix_header.split(t,maxsplit=1)[0] for t in texts[report['readme_appendix']['start_page']-1:])
compact=lambda s:re.sub(r'[\s\u0590-\u05ff]+','',manual.clean(s))
searchable=compact(appendix_text)

def appendix_boxes(page):
    """Read any full-width introduction before the two columns below it."""
    region=report['column_regions'].get(str(page.page_number))
    if not region:
        yield (manual.M,44,manual.W-manual.M,748)
        return
    top,bottom=region['top'],region['bottom']
    if report['page_layouts'][str(page.page_number)]=='readme-mixed':
        yield (manual.M,44,manual.W-manual.M,top)
    yield (manual.M,top,manual.M+manual.COL,bottom)
    yield (manual.M+manual.COL+manual.GUTTER,top,manual.W-manual.M,bottom)

fragments=0
for element in manual.README_ROOT.xpath('.//p|.//pre|.//li[not(p) and not(ul) and not(ol) and not(pre)]'):
    for fragment in element.itertext():
        if len(fragment.strip())<=3:continue
        fragments+=1
        if re.search('[\u0590-\u05ff]',fragment):
            # pypdf drops the Latin prefix in mixed-direction text; pdfplumber
            # reads the actual glyph positions independently for these lines.
            with pdfplumber.open(pdf_path) as document:
                page_text='\n'.join(page.crop(box).extract_text() or ''
                    for page in document.pages[report['readme_appendix']['start_page']-1:]
                    for box in appendix_boxes(page))
            assert compact(fragment) in compact(page_text),('Missing mixed-direction README text',fragment)
        else:assert compact(fragment) in searchable,('README text omitted',fragment[:120])
for section in manual.README_HEADINGS:
    assert section['key'] in report['destinations'],('README bookmark missing',section['title'])
assert len(pages[0].images)==0, 'The cover logo must remain vector, not a raster image'
# Compare the painted paths with the actual artwork. Curve counts alone also
# include unrelated cover decorations and miss straight edges in the lettering.
logo=manual.etree.parse(str(ROOT/'src/assets/dnr-logo.svg')).getroot()
commands={'M':b'm','L':b'l','C':b'c','Z':b'h'}
painted=[]
current_path=[]
for operands,operator in pages[0].get_contents().operations:
    if operator==b'n':current_path=[]
    elif operator in commands.values():current_path.append((operator,tuple(map(float,operands))))
    elif operator==b'f*':painted.append(current_path)
assert len(logo)>0, 'Empty logo'
for element in logo:
    expected_path=[(commands[op],tuple(map(float,values.split())))
                   for op,values in re.findall(r'([MLCZ])([^MLCZ]*)',element.get('d'))]
    assert expected_path in painted, 'Cover does not match the current MOED logo'
reverse_pages=0
sparse_pages_checked=0
figure_dpis=[]
with pdfplumber.open(pdf_path) as document:
    for number,page in enumerate(document.pages,1):
        if number in figure_pages:
            for image in page.images:
                dpi=min(image['srcsize'][0]*72/(image['x1']-image['x0']),image['srcsize'][1]*72/(image['y1']-image['y0']))
                assert dpi>=DPI-.01,('Screenshot below minimum effective DPI',figure_pages[number]['id'],dpi)
                figure_dpis.append(dpi)
        layout=report['page_layouts'][str(number)]
        if layout in ('columns','mixed','readme-columns','readme-mixed','readme-wide'):
            body=page.crop((manual.M,42,manual.W-manual.M,740)).extract_text() or ''
            lines=[line for line in body.splitlines() if line.strip()]
            assert len(lines)>=4 and len(body.split())>=30,('Stray continuation page',number,body)
            sparse_pages_checked+=1
        reverse=number>=report['readme_appendix']['start_page']
        if reverse:
            reverse_pages+=1
            assert any(rect['x0']==0 and rect['y0']==0 and rect['x1']==612 and rect['y1']==792 and rect['non_stroking_color']==(0,0,0) for rect in page.rects),('Missing black page background',number)
        for char in page.chars:
            if not char['text'].strip():continue
            assert 30<=char['x0']<=char['x1']<=584 and 10<=char['top']<=char['bottom']<=782,('Text outside page margins',number,char['text'])
            if reverse:assert char['non_stroking_color']==(1,1,1),('README text must be white',number,char['text'],char['non_stroking_color'])
            region=report.get('column_regions',{}).get(str(number))
            if region and region['top']<=char['top']<region['bottom']:
                assert char['x1']<=manual.W-manual.M+.5,('Text exceeds column margin',number,char['text'])
                assert char['x1']<=manual.M+manual.COL+.5 or char['x0']>=manual.M+manual.COL+manual.GUTTER-.5,('Text crosses column gutter',number,char['text'])
assert report['automatic_word_breaks']==0
assert len(report['full_width_blocks'])>=5
for block in report['full_width_blocks']:
    assert abs(block['width']-manual.CW)<.1,('Reference block not full width',block)
reference_pages={block['label']:block['page'] for block in report['full_width_blocks']}
for label,expected in [
    ('Capability / Reviewer / Editor / Administrator', ['Reviewer', 'Editor', 'Administrator']),
    ('Destination or Action / Keys', ['Quick Jump', 'Command + Shift + Z', 'Control + Command + A']),
]:
    assert label in reference_pages, ('Missing reference table',label)
    table_text=' '.join(texts[reference_pages[label]-1].split())
    for term in expected:
        assert term in table_text, ('Missing reference table entry',label,term)
result={'pages':len(pages),'screenshots':len(shots),'internal_links':links,'bookmarks':outline_count,'chapter_targets':'14/14 valid','walkthrough_layout':'all screenshots, captions, and steps remain on one page','external_pdf_actions':0,'readme_appendix':{'sections':len(manual.README_HEADINGS),'text_fragments_verified':fragments,'attachment_bytes':len(readme),'attachment_matches_current_source':True,'sha256':hashlib.sha256(readme).hexdigest()}}
result['format']={'reference_text':'two columns','walkthrough_instructions':'two columns below spanning screenshots','readme_reverse_pages':reverse_pages,'readme_colors':'white text on black','cover_logo':'native SVG paths; no raster image or white backdrop','column_gutters':'clear'}
result['format'].update({'full_width_reference_blocks':len(report['full_width_blocks']),'automatic_word_breaks':0})
result['format'].update({'sparse_reference_pages_checked':sparse_pages_checked,'stray_continuation_pages':0,'paragraph_widows_and_orphans':'disabled','screenshot_footer_policy':report['screenshot_footer_policy']})
result['release']={'version':manual.VERSION,'edition_date':manual.EDITION_DATE,'cover_and_metadata':'verified'}
result['screenshot_quality']={'native_png_figures':len(shots),'lossless_embedded_figures':len(figure_dpis),
    'source_capture_dpi':DPI,'minimum_effective_dpi':round(min(figure_dpis),2),'source_pixels':'identical to included capture pixels',
    'resampling':False,'sharpening':False}
(ROOT/'docs/user-manual/verification.json').write_text(json.dumps(result,indent=2)+'\n')
print(json.dumps(result,indent=2))
