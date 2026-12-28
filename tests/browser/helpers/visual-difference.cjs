'use strict';

// Fraction of pixels with any channel differing by more than the given number of levels.
async function visualDifference(page, a, b, channelTolerance = 0) {
    if (a.equals(b)) return 0;
    return page.evaluate(async ({a, b, channelTolerance}) => {
        const decode = async data => {
            const image = new Image();
            image.src = 'data:image/png;base64,' + data;
            await image.decode();
            const canvas = document.createElement('canvas');
            canvas.width = image.width;
            canvas.height = image.height;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(image, 0, 0);
            return ctx.getImageData(0, 0, image.width, image.height);
        };
        const left = await decode(a), right = await decode(b);
        if (left.width !== right.width || left.height !== right.height) return 1;
        let changed = 0;
        for (let i = 0; i < left.data.length; i += 4) {
            for (let j = i; j < i + 4; j++) {
                if (Math.abs(left.data[j] - right.data[j]) > channelTolerance) {
                    changed++;
                    break;
                }
            }
        }
        return changed / (left.width * left.height);
    }, {a: a.toString('base64'), b: b.toString('base64'), channelTolerance});
}

module.exports = {visualDifference};
