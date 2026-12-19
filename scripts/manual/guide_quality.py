"""Quality checks shared by both PDF guides and their online examples."""
import hashlib
import json
from pathlib import Path

from PIL import Image

ROOT = Path(__file__).resolve().parents[2]
DPI = json.loads(Path(__file__).with_name('guide-settings.json').read_text())['capture_dpi']


def check_png(image, name):
    assert image.format == 'PNG', ('Expected a lossless PNG', name)
    density = image.info.get('dpi', ())
    # PNG stores whole pixels per metre.
    assert len(density) == 2 and all(abs(value - DPI) < .013 for value in density), ('Incorrect PNG density', name, density)


def check_capture(shot, source, path):
    name, capture = shot['id'], shot['capture']
    check_png(source, name)
    assert capture['dpi'] == DPI and source.size == tuple(capture['native_pixels']), ('Incorrect capture metadata', name)
    assert capture['sha256'] == hashlib.sha256(path.read_bytes()).hexdigest(), ('Screenshot source changed', name)
    if 'render_dpi' in capture:
        assert capture['render_dpi'] == DPI, ('Incorrect report rendering resolution', name)
    else:
        scale = DPI / 96
        assert capture['device_scale_factor'] == scale, ('Incorrect browser scale', name)
        bounds = capture.get('clip') or capture.get('clip_css') or capture.get('viewport') or capture['viewport_css']
        for actual, axis in zip(source.size, ('width', 'height')):
            assert abs(actual - bounds[axis] * scale) <= 1, ('Browser pixels do not match CSS bounds', name, axis)
    if shot.get('web_example'):
        example = ROOT / 'src/assets/docs/examples' / (name + '.png')
        with Image.open(example) as image:
            check_png(image, name)
            if name in ('quick-jump', 'message-jump'):
                # The dialog alone is cropped for the manuals, regardless of the PDF theme.
                assert abs(image.width - 550 * DPI / 96) <= 6, ('Unexpected dialog resolution', name)
                assert min(image.getpixel((image.width // 2, image.height // 8))[:3]) >= 245, ('Expected light dialog', name)
            else:
                assert image.size == source.size, ('Web example lost native pixels', name)


def compress_large_figures(writer):
    """Keep native RGB figures lossless and the guides below the repository size limit."""
    from zlib import compress, decompress
    from PIL.PngImagePlugin import getchunks
    from pypdf.generic import DictionaryObject, NameObject, NumberObject, StreamObject

    for page in writer.pages:
        for ref in page.get('/Resources', {}).get('/XObject', {}).values():
            image = ref.get_object()
            if (image.get('/Subtype') != '/Image' or image.get('/ColorSpace') != '/DeviceRGB'
                    or image.get('/BitsPerComponent') != 8 or '/DecodeParms' in image
                    or image.get('/Filter') not in (['/FlateDecode'], '/FlateDecode')):
                continue
            # Read the encoded stream directly. Decoding via pypdf would cache
            # hundreds of megabytes of raw RGB data until the writer closes.
            original = StreamObject.get_data(image)
            if len(original) < 512 * 1024:
                continue
            # A stronger Flate pass saves space on text-heavy screenshots.
            # Reserve the more expensive PNG row prediction for larger figures.
            if len(original) < 3 * 1024 * 1024:
                encoded = compress(decompress(original), level=9)
                if len(encoded) < len(original):
                    StreamObject.set_data(image, encoded)
                continue
            size = int(image['/Width']), int(image['/Height'])
            with Image.frombytes('RGB', size, decompress(original)) as rgb:
                encoded = b''.join(data for kind, data, _ in getchunks(rgb) if kind == b'IDAT')
            if len(encoded) >= len(original):
                continue
            StreamObject.set_data(image, encoded)
            image[NameObject('/Filter')] = NameObject('/FlateDecode')
            image[NameObject('/DecodeParms')] = DictionaryObject({
                NameObject('/Predictor'): NumberObject(15),
                NameObject('/Colors'): NumberObject(3),
                NameObject('/Columns'): NumberObject(size[0]),
            })
