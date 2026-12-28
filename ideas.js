/**
 * Automatically adds "Use This Template" buttons to all template cards.
 * Parses the visible config-box content to extract template settings.
 * Intelligently determines scoring mode (rank vs weights) based on template type.
 */
(function() {
  'use strict';
  
  // Category mapping: icon name -> category value for index.html
  const CATEGORY_MAP = {
    'rsvp': 'rsvp',
    'meeting_room': 'meeting_room',
    'event': 'event',
    'cake': 'cake',
    'directions_walk': 'directions_walk',
    'nightlife': 'nightlife',
    'groups': 'groups',
    'how_to_vote': 'how_to_vote',
    'liquor': 'drinks',
    'local_cafe': 'coffee',
    'breakfast_dining': 'breakfast_dining',
    'restaurant': 'dinner',
    'movie': 'movie',
    'event_available': 'study', // the Booking category is stored as 'study'
    'calendar_add_on': 'appointment',
    'sports_soccer': 'sport',
    'flight': 'travel',
    'celebration': 'reunion'
  };
  
  // Date range mapping: text -> URL parameter
  const RANGE_MAP = {
    '1 day': '1day',
    '2 days': '2days',
    '3 days': '3days',
    '5 days': '5days',
    '1 week': '1week',
    '10 days': '10days',
    '2 weeks': '2weeks',
    '1 month': '1month',
    '2 months': '2months',
    '3 months': '3months'
  };
  
  // Keywords that indicate WEIGHTS mode with EQUAL weights (voting/polls)
  // All options are equally valid choices
  const EQUAL_WEIGHT_KEYWORDS = [
    'vote', 'poll', 'choose', 'choice', 'pick', 'select',
    'thunder', 'phoenix', 'titans', 'wildcats', // Team names
    'thai', 'burger', 'sushi', 'pizza', 'italian', 'mexican', // Food choices
    'beach', 'city', 'mountain', 'lodge', 'hotel', // Venue choices
    'bbq', 'trivia', 'bowling', 'karaoke', // Activity choices
    'fish', 'vegetarian', 'chicken', 'beef', 'vegan' // Meal choices
  ];
  
  // Keywords that indicate WEIGHTS mode with CUSTOM weights (priority/levels)
  const PRIORITY_KEYWORDS = ['high', 'medium', 'low', 'critical', 'urgent'];
  
  // Keywords that indicate RANK mode (availability/preference order)
  const RANK_KEYWORDS = [
    'yes', 'no', 'maybe', 'available', 'unavailable', 'free', 'busy', 
    'tentative', 'in', 'out', 'attending', 'can', 'online', 'offline',
    'playing', 'interested', 'booked', 'need', 'flexible',
    '1st', '2nd', '3rd', 'first', 'second', 'third'
  ];
  
  /**
   * Determines the scoring mode and weights based on status labels
   */
  function determineScoring(statuses, templateTitle) {
    if (!statuses || statuses.length === 0) {
      return { mode: 'rank', weights: null };
    }
    
    const lowerStatuses = statuses.map(s => s.toLowerCase());
    const lowerTitle = (templateTitle || '').toLowerCase();
    
    // Check if this is a voting/poll scenario (equal weights)
    const isVoting = lowerTitle.includes('vote') || 
                     lowerTitle.includes('poll') ||
                     lowerTitle.includes('choice') ||
                     lowerStatuses.some(s => EQUAL_WEIGHT_KEYWORDS.some(kw => s.includes(kw)));
    
    // Check if this is a priority scenario (custom weights)
    const isPriority = lowerStatuses.some(s => PRIORITY_KEYWORDS.some(kw => s.includes(kw)));
    
    // Check if this is a standard availability/rank scenario
    const isRank = lowerStatuses.some(s => RANK_KEYWORDS.some(kw => s === kw || s.startsWith(kw)));
    
    // Single status option = equal weight (sign-up style)
    if (statuses.length === 1) {
      return { mode: 'weights', weights: [1] };
    }
    
    // Voting/polls: all options equal weight
    if (isVoting && !isRank) {
      const weights = statuses.map(() => 1);
      return { mode: 'weights', weights };
    }
    
    // Priority: High=3, Medium=2, Low=1 (or similar)
    if (isPriority) {
      const weights = statuses.map(s => {
        const lower = s.toLowerCase();
        if (lower.includes('high') || lower.includes('critical') || lower.includes('urgent')) return 3;
        if (lower.includes('medium') || lower.includes('normal')) return 2;
        if (lower.includes('low') || lower.includes('minor')) return 1;
        return 1;
      });
      return { mode: 'weights', weights };
    }
    
    // Sign-up/roster style: positive options get equal weight, negative get 0
    const signupKeywords = ["i'll do it", "i can", "i'm in", "can help", "backup", "can babysit", "can drive", "i'm home", "booked", "need it"];
    const isSignup = lowerStatuses.some(s => signupKeywords.some(kw => s.includes(kw)));
    
    if (isSignup) {
      const weights = statuses.map(s => {
        const lower = s.toLowerCase();
        // Negative options get 0
        if (lower.includes('not') || lower.includes("can't") || lower.includes('out') || lower.includes('busy')) return 0;
        // Backup/secondary options get 1
        if (lower.includes('backup') || lower.includes('help') || lower.includes('maybe') || lower.includes('flexible')) return 1;
        // Primary positive options get 2
        return 2;
      });
      return { mode: 'weights', weights };
    }
    
    // Default: use rank mode (position determines score)
    return { mode: 'rank', weights: null };
  }
  
  /**
   * Extracts template configuration from a config-box element
   */
  function extractConfig(configBox, card) {
    const config = {};
    const rows = configBox.querySelectorAll('.config-row');
    
    // Get template title from h3
    const h3 = card.querySelector('h3');
    const templateTitle = h3 ? h3.textContent.trim() : '';
    
    rows.forEach(row => {
      const label = row.querySelector('.config-label');
      const value = row.querySelector('.config-value');
      if (!label || !value) return;
      
      const labelText = label.textContent.trim().toLowerCase().replace(':', '');
      
      switch (labelText) {
        case 'title':
          // Extract title from quoted text
          const titleMatch = value.textContent.match(/"([^"]+)"/);
          if (titleMatch) config.title = titleMatch[1];
          break;
          
        case 'category':
          // Extract category from icon
          const catIcon = value.querySelector('.material-symbols-outlined');
          if (catIcon) {
            const iconName = catIcon.textContent.trim();
            config.category = CATEGORY_MAP[iconName] || 'groups';
          }
          break;
          
        case 'date':
          // Map date text to range parameter
          const dateText = value.textContent.trim().toLowerCase();
          for (const [text, param] of Object.entries(RANGE_MAP)) {
            if (dateText.includes(text)) {
              config.range = param;
              break;
            }
          }
          // Check for exclude weekends
          if (dateText.includes('exclude weekend')) {
            config.weekends = '0';
          }
          break;
          
        case 'slots':
          // Extract slot labels from chip-preview elements
          const slotChips = value.querySelectorAll('.chip-preview:not(.chip-status)');
          if (slotChips.length > 0) {
            config.slots = Array.from(slotChips).map(c => c.textContent.trim()).join(',');
          }
          break;
          
        case 'statuses':
        case 'options':
          // Extract status labels from chip-status elements
          // Note: Templates use "Options:" label but URL param is "statuses"
          const statusChips = value.querySelectorAll('.chip-status');
          if (statusChips.length > 0) {
            config.statusList = Array.from(statusChips).map(c => c.textContent.trim());
            config.statuses = config.statusList.join(',');
          }
          break;
          
        case 'date display':
          // Extract date filter mode from first chip-status element
          const dfChip = value.querySelector('.chip-status');
          if (dfChip) {
            const dfText = dfChip.textContent.trim().toLowerCase();
            if (dfText === 'only chosen') config.datefilter = 'only';
            else if (dfText === 'all except') config.datefilter = 'except';
          }
          break;
          
        case 'people per slot':
          // Booking form: "1".."20" (anything else = normal calendar)
          const cap = parseInt(value.textContent, 10);
          if (cap >= 1 && cap <= 20) config.cap = String(cap);
          break;

        case 'bookings per person':
          // "No limit" = 0, otherwise "N per day" or "N in total" (1..20)
          const perText = value.textContent.trim().toLowerCase();
          const per = parseInt(perText, 10);
          if (perText === 'no limit') config.per = '0';
          else if (per >= 1 && per <= 20) {
            config.per = String(per);
            if (perText.includes('in total')) config.total = '1';
          }
          break;

        case 'privacy':
          // "Open", "Blind", "Hidden" or "Hidden + private names"
          const privText = value.textContent.trim().toLowerCase();
          if (privText.startsWith('blind')) config.privacy = 'blind';
          else if (privText.startsWith('hidden')) {
            config.privacy = 'hidden';
            if (privText.includes('private names')) config.names = 'hidden';
          } else if (privText.startsWith('open')) config.privacy = 'open';
          break;

        case 'scoring':
          // Extract explicit scoring mode and optional weights
          // Format: "Rank" or "Weights (3, 2, 1)"
          const scoringText = value.textContent.trim();
          const weightsMatch = scoringText.match(/[Ww]eights?\s*\(([^)]+)\)/);
          if (weightsMatch) {
            config.explicitMode = 'weights';
            config.explicitWeights = weightsMatch[1].split(',').map(w => parseInt(w.trim(), 10) || 0).join(',');
          } else if (scoringText.toLowerCase().includes('rank')) {
            config.explicitMode = 'rank';
          }
          break;
      }
    });
    
    // Determine scoring mode and weights
    // Use explicit scoring if provided; otherwise auto-detect from statuses
    if (config.explicitMode) {
      config.mode = config.explicitMode;
      if (config.explicitWeights) {
        config.weights = config.explicitWeights;
      }
      delete config.explicitMode;
      delete config.explicitWeights;
    } else if (config.statusList) {
      const scoring = determineScoring(config.statusList, templateTitle);
      config.mode = scoring.mode;
      if (scoring.weights) {
        config.weights = scoring.weights.join(',');
      }
    }
    if (config.statusList) delete config.statusList;
    
    return config;
  }
  
  /**
   * Builds the URL for a template configuration
   */
  function buildTemplateUrl(config) {
    const params = new URLSearchParams();
    params.set('template', '1');
    
    if (config.title) params.set('title', config.title);
    if (config.category) params.set('category', config.category);
    if (config.slots) params.set('slots', config.slots);
    if (config.statuses) params.set('statuses', config.statuses);
    if (config.mode) params.set('mode', config.mode);
    if (config.weights) params.set('weights', config.weights);
    if (config.range) params.set('range', config.range);
    if (config.weekends) params.set('weekends', config.weekends);
    if (config.datefilter) params.set('datefilter', config.datefilter);
    if (config.cap) params.set('cap', config.cap);
    if (config.cap && config.per) params.set('per', config.per);
    if (config.cap && config.total) params.set('total', config.total);
    if (config.privacy) params.set('privacy', config.privacy);
    if (config.names) params.set('names', config.names);
    
    return 'index.html?' + params.toString();
  }
  
  /**
   * Creates a "Use This Template" button element
   */
  function createButton(url) {
    const btn = document.createElement('a');
    btn.href = url;
    btn.className = 'use-template-btn';
    btn.innerHTML = '<span class="material-symbols-outlined">add_circle</span> Use This Template';
    return btn;
  }

  /**
   * Example buttons come from site config (Admin -> Setup -> Template examples). Each item
   * names a card by its data-tpl key.
   * Until that section is saved the seeds written into the cards themselves are used
   * (data-example), so the page works out of the box; afterwards the config wins, which is
   * what makes removing an example in the admin stick.
   * @type {Map<string, object>|null}
   */
  let exampleByCard = null;

  /**
   * Looser key for matching, with non-alphanumerics removed. Guards against config saved by
   * an older sanitiser that stripped the hyphens out of card keys ("team-name-vote" was
   * stored as "teamnamevote"), which would otherwise leave every button unmatched.
   * @param {string} s
   * @returns {string}
   */
  function looseKey(s) {
    return String(s || '').toLowerCase().replace(/[^a-z0-9]/g, '');
  }

  async function loadExamples() {
    try {
      const resp = await fetch('api.php?action=get_site_config', { method: 'GET', credentials: 'same-origin' });
      if (!resp.ok) return;
      const data = await resp.json();
      const items = data && data.config && data.config.examples && data.config.examples.items;
      if (!Array.isArray(items)) return;
      exampleByCard = new Map();
      items.forEach(it => {
        if (it && it.card && it.url) exampleByCard.set(String(it.card), it);
      });
    } catch (e) {
      console.warn('Example links unavailable:', e);
    }
  }

  /**
   * The example for one card, from config when it exists, otherwise the in-page seed.
   * @param {HTMLElement} card
   * @returns {object|null}
   */
  function exampleFor(card) {
    const key = card.dataset.tpl || '';
    if (exampleByCard) {
      if (!key) return null;
      const exact = exampleByCard.get(key);
      if (exact) return exact;
      // Fall back to a loose match so keys saved before the sanitiser fix still resolve
      const want = looseKey(key);
      for (const [savedKey, item] of exampleByCard) {
        if (looseKey(savedKey) === want) return item;
      }
      return null;
    }
    if (!card.dataset.example) return null;
    return {
      url: card.dataset.example,
      emoji: card.dataset.exampleEmoji || ''
    };
  }

  /**
   * Build an example button. Text and icon use textContent, so nothing from config is
   * ever parsed as HTML.
   * @param {{url:string, label?:string, icon?:string, emoji?:string}} item
   * @returns {HTMLElement}
   */
  function createExampleButton(item) {
    const label = item.label || 'See an example';
    const btn = document.createElement('a');
    btn.className = 'use-template-btn is-example';
    btn.href = item.url;
    btn.target = '_blank';
    btn.rel = 'noopener';

    const icon = document.createElement('span');
    icon.className = 'material-symbols-outlined';
    icon.setAttribute('aria-hidden', 'true');
    icon.textContent = item.icon || 'visibility';
    btn.appendChild(icon);

    const text = document.createElement('span');
    text.textContent = label;
    btn.appendChild(text);

    if (item.emoji) {
      btn.title = `Emoji guarded: pick ${item.emoji}, then join with any name.`;
      btn.setAttribute('aria-label', `${label} (emoji ${item.emoji})`);
    }
    return btn;
  }

  /**
   * Adds both buttons to one card, side by side.
   * @param {HTMLElement} card
   */
  function addCardButtons(card) {
    const configBox = card.querySelector('.config-box');
    const example = exampleFor(card);

    const actions = document.createElement('div');
    actions.className = 'template-actions';

    if (configBox) {
      const config = extractConfig(configBox, card);
      if (config.slots || config.statuses) actions.appendChild(createButton(buildTemplateUrl(config)));
    }
    if (example) actions.appendChild(createExampleButton(example));

    if (!actions.childElementCount) return;

    // Sit below the card's tip text when there is one, so the buttons stay last
    const anchor = card.querySelector('.tip-box') || configBox;
    if (anchor) anchor.insertAdjacentElement('afterend', actions);
    else card.appendChild(actions);
  }

  // Process all template cards
  const cards = document.querySelectorAll('.template-card');

  loadExamples().then(() => {
    cards.forEach(addCardButtons);
  });

})();
