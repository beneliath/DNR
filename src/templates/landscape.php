<svg class="landscape" aria-hidden="true" focusable="false" viewBox="0 0 1000 900" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
  <defs>
    <linearGradient id="ridge-sky" x2="0" y2="1">
      <stop stop-color="var(--sky-high)"/><stop offset=".53" stop-color="var(--sky-mid)"/><stop offset=".83" stop-color="var(--sky-low)"/><stop offset="1" stop-color="var(--sunlight)"/>
    </linearGradient>
    <linearGradient id="ridge-water" x2=".18" y2="1">
      <stop stop-color="var(--sunlight)"/><stop offset=".32" stop-color="var(--sky-low)"/><stop offset=".73" stop-color="var(--sky-mid)"/><stop offset="1" stop-color="var(--ridge-near)"/>
    </linearGradient>
    <radialGradient id="ridge-halo">
      <stop stop-color="var(--sunlight)"/><stop offset="1" stop-color="var(--sunlight)" stop-opacity="0"/>
    </radialGradient>
    <g id="ridge-fir" fill="currentColor">
      <path d="M0 0l-3-2 1-29-26 6 9-9-5 1 10-10-8 1 11-14-8 2 11-14-6 1 9-17-4 1 9-32 8 32-3-1 8 16-6-2 10 16-7-2 12 16-10-3 14 14-9-3 10 9-25-7L3 0Z"/>
    </g>
    <g id="ridge-grove">
      <use href="#ridge-fir" transform="scale(.47)"/><use href="#ridge-fir" transform="translate(18 0) scale(.75)"/>
      <use href="#ridge-fir" transform="translate(41 3) scale(.55)"/><use href="#ridge-fir" transform="translate(60 1) scale(.89)"/>
      <use href="#ridge-fir" transform="translate(79 2) scale(.38)"/>
    </g>
    <path id="ridge-wing-left" d="M-16-4Q-6-5 0 2V6Q-6-1-16-4"/>
    <path id="ridge-wing-right" d="M0 2Q4-6 15-8Q4-3 0 6Z"/>
    <path id="ridge-star" d="M0-6 1-1 5 0 1 1 0 6-1 1-5 0-1-1Z"/>
    <path id="ridge-cloud-bank" d="M15 257q45-14 126-13 37-26 93-18 69 5 84 14l126 15ZM673 299q48-8 90-8 39-24 109-16 24-17 70-16l58 6q65 2 140 35ZM383 367q54-13 115-8l31 3 117 6ZM104 321q87-14 137-7l119 9Z"/>
    <path id="ridge-wisps" d="M294 269h138l-57 4Zm430 42h132l-52 4ZM72 196q73-9 159 1Zm484-15 260-4-132-4Z"/>
    <g id="ridge-house"><path fill="var(--ridge-mid)" d="M0 0v-11l9-8 8 8V0z"/><path fill="var(--lights)" d="M5-4v-5h3v5m3 0v-5h2v5"/></g>
  </defs>
  <path fill="url(#ridge-sky)" d="M0 0h1000v542H0z"/>
  <circle class="ridge-sun" cx="599" cy="368" r="295" fill="url(#ridge-halo)" opacity=".76"/>
  <g class="ridge-stars" fill="#fff">
    <?php foreach ([[230,192], [172,73], [540,93], [647,237], [811,165], [439,309], [318,275], [910,254], [727,330]] as [$starX, $starY]): ?>
      <g transform="translate(<?= $starX ?> <?= $starY ?>)">
        <use href="#ridge-star"/>
        <circle cx="37" cy="42" r="1.4"/>
        <circle cx="-57" cy="-23" r="1"/>
        <circle cx="98" cy="-12" r="1.7"/>
      </g>
    <?php endforeach; ?>
  </g>
  <g fill="var(--sun)">
    <g class="ridge-sun">
      <circle cx="599" cy="368" r="104" opacity=".09"/><circle cx="599" cy="368" r="80" opacity=".18"/><circle cx="599" cy="368" r="60"/>
    </g>
    <g class="ridge-clouds" opacity=".68"><use href="#ridge-cloud-bank"/><use href="#ridge-cloud-bank" x="-1200"/></g>
    <g class="ridge-wisps" opacity=".5"><use href="#ridge-wisps"/><use href="#ridge-wisps" x="-1200"/></g>
  </g>
  <g class="ridge-flock" fill="var(--bird)">
    <g class="ridge-glide">
      <g transform="translate(433 350) rotate(8) scale(.87)"><use href="#ridge-wing-left"/><use href="#ridge-wing-right"/></g>
      <g transform="translate(478 322) rotate(-7) scale(1.12)"><use href="#ridge-wing-left"/><use href="#ridge-wing-right"/></g>
      <g transform="translate(511 344) scale(.57)"><use href="#ridge-wing-left"/><use href="#ridge-wing-right"/></g>
      <g transform="translate(386 329) scale(.5)"><use href="#ridge-wing-left"/><use href="#ridge-wing-right"/></g>
    </g>
  </g>
  <path fill="var(--ridge-far)" d="M0 366l80-23 85 35 81-22 42 21 62-29 74 46 46-14 62 35 39-21 30 18 48-31 26 9 64-53 26 18 45-8 77 45 113-33v182H0Z"/>
  <path fill="var(--ridge-mid)" d="M0 332l70 20 124-65 27 22 16-2 54 51 23-6 39 35 34-6 79 62 52 15 41 26 97-51 36-12 22-23 29-3 86-78 28 13 15 28 37 9 91-46v215H0Z"/>
  <path fill="var(--ridge-snow)" d="m194 287 27 22 16-2 54 51 23-6 39 35-41-17-25 3-47-39 10 24-37-36-11 1 11 30-23-36-33 12Zm635 30-86 78-29 3-22 23 35-15 23 3 34-23-10 21 33-43 9-1-1 14 15-41 26 15-10-19Z"/>
  <path fill="var(--ridge-deep)" opacity=".72" d="m0 366 87-9 79 30 36-3 82 44 32-4 134 37 55 30 126 17 100-61 80-23 69-37 120-31v188H0Z"/>
  <path fill="url(#ridge-water)" d="M0 510h1000v390H0z"/>
  <g class="ridge-reflection" fill="var(--sun)" opacity=".87">
    <path d="M521 511h139l-37 5 56 2-142 4 30-6ZM522 538h99l-14 6ZM569 558l106-3-80 6ZM514 589l146-6-73 8ZM544 626h80l-43 4Z"/>
    <path d="M529 529l134-3-57 7ZM548 547l128-3-69 7ZM538 569h116l-87 4ZM556 603l111-4-73 9Z"/>
  </g>
  <path fill="var(--ridge-mid)" opacity=".62" d="m415 552 114 1-62 3Zm233 24 208-5-66 7Zm-366 18 231-3-124 6Zm124 28 122-4-46 6Zm209 27 217-4-124 8Zm-234 41 222-6-62 6Z"/>
  <g color="var(--ridge-near)">
    <use href="#ridge-grove" transform="translate(661 508) scale(.28)"/><use href="#ridge-grove" transform="translate(684 506) scale(.4)"/>
    <use href="#ridge-house" x="711" y="504"/><use href="#ridge-house" x="727" y="501"/><use href="#ridge-house" x="776" y="492"/>
    <path fill="var(--ridge-mid)" d="M746 504v-31l7-29 7 29v6l15 9v16Z"/><path fill="var(--lights)" d="M751 481v-7h4v7m6 15v-7h6v7"/>
    <use href="#ridge-grove" transform="translate(798 492) scale(.54)"/><use href="#ridge-grove" transform="translate(845 475) scale(.66)"/>
    <path fill="currentColor" d="M637 511q184-16 281-86l82-26v139l-175 2-104-8 98-5-54-9Z"/>
    <path fill="currentColor" d="M0 444q211-12 338 45l86 18 89 10-118 9 54 10-286 30L0 611Z"/>
    <use href="#ridge-grove" transform="translate(355 508) scale(.45)"/><use href="#ridge-grove" transform="translate(296 492) scale(.69)"/>
    <use href="#ridge-grove" transform="translate(190 473) scale(1.17)"/>
  </g>
  <g color="var(--ridge-front)">
    <path fill="currentColor" d="M0 474q118 41 211 92l182 34-231 31L0 725Zm1000 4-80 49-98 68-127 23 85 9-77 9 297 68Z"/>
    <use href="#ridge-grove" transform="translate(846 588) scale(1.37)"/><use href="#ridge-grove" transform="translate(950 559) scale(2.2)"/>
    <use href="#ridge-grove" transform="translate(798 604) scale(.62)"/><use href="#ridge-grove" transform="translate(186 583) scale(1)"/>
    <use href="#ridge-grove" transform="translate(26 553) scale(2)"/>
  </g>
  <path fill="var(--ridge-near)" d="M1000 669Q655 681 452 824l548 76Z"/>
  <g color="var(--ridge-ink)">
    <path fill="currentColor" d="M0 623q101 13 267 94l153 67 84 12q72-15 145-23l150-51 201-50v228H0Z"/>
    <use href="#ridge-grove" transform="translate(0 729) scale(3.8)"/><use href="#ridge-grove" transform="translate(232 761) scale(1.24)"/>
    <use href="#ridge-grove" transform="translate(817 730) scale(2.5)"/><use href="#ridge-grove" transform="translate(693 774) scale(1.45)"/>
    <use href="#ridge-grove" transform="translate(394 801) scale(.58)"/><use href="#ridge-grove" transform="translate(542 800) scale(.94)"/>
  </g>
</svg>
