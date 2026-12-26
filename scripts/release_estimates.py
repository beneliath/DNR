"""Wall-clock forecasts from completed release stages. Never control a host deadline."""
from datetime import datetime
import statistics
import time

from release_cache import read_json, write_json


def load(timings, path):
    if timings:
        history = read_json(path).get('samples')
        timings['history'] = history[:10] if isinstance(history, list) else []
        timings['measured'] = {}


def timestamp(value):
    return datetime.fromisoformat(value.replace('Z', '+00:00')).timestamp()


def record(timings, path, jobs):
    if not timings:
        return
    try:
        image = next(j for j in jobs if j['name'] == 'release-image')
        start = min(timestamp(j['startedAt']) for j in jobs if j.get('startedAt'))
        built, done = timestamp(image['startedAt']), timestamp(image['completedAt'])
    except (KeyError, StopIteration, TypeError, ValueError):
        return
    sample = dict(timings['measured'], checks=round(built - start), images=round(done - built))
    write_json(path, {'samples': [sample, *timings['history'][:9]]})


def remaining(timings, phase, elapsed, guide_seconds=0):
    """Range per stage, using recent observations plus a margin for cold or slow runners."""
    after = timings['post_merge']
    defaults = {'PR': timings['pre_merge'], 'checks': max(60, (after - 180) * .45),
                'images': max(60, (after - 180) * .55), 'publication': 180}
    stages = list(defaults)
    if phase == 'CI':
        phase = 'checks'
    low = high = guide_seconds
    for name in stages[stages.index(phase):]:
        samples = [row[name] for row in timings.get('history', []) if isinstance(row, dict)
                   and isinstance(row.get(name), (int, float)) and 0 < row[name] < 3 * 3600]
        typical = statistics.median(samples) if samples else defaults[name]
        earliest = min([typical * .85, *samples])
        latest = max([typical * 1.3, *samples])
        spent = elapsed if name == phase else 0
        if spent > latest:
            return None
        low += max(0, earliest - spent)
        high += latest - spent
    return round(low), round(high)


def active_phase(jobs, elapsed):
    image = next((j for j in jobs if j['name'] == 'release-image' and j['status'] == 'in_progress'), None)
    if image and image.get('startedAt'):
        start = timestamp(image['startedAt'])
        return 'images', max(0, time.time() - start)
    starts = [timestamp(j['startedAt'])
              for j in jobs if j.get('startedAt') and j['status'] in ('in_progress', 'completed')]
    return 'CI', max(elapsed, time.time() - min(starts)) if starts else elapsed
