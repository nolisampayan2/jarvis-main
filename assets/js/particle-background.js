(() => {
  'use strict';

  const canvas = document.querySelector('[data-particle-network]');
  if (!(canvas instanceof HTMLCanvasElement)) return;

  const context = canvas.getContext('2d', { alpha: true });
  if (!context) return;

  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const scopedToParent = canvas.dataset.particleScope === 'parent';
  const sizeTarget = scopedToParent ? canvas.parentElement : null;
  const particles = [];
  let width = 0;
  let height = 0;
  let pixelRatio = 1;
  let connectionDistance = 125;
  let connectionOpacity = 0.2;
  let animationFrame = null;
  let resizeFrame = null;
  let lastFrameTime = 0;
  let targetFrameInterval = 1000 / 60;
  let sizeObserver = null;
  let motionWasReduced = false;

  function motionIsReduced() {
    return reducedMotion.matches || document.body.classList.contains('reduce-motion');
  }

  function performanceProfile() {
    const area = width * height;
    if (width <= 480) {
      return {
        count: Math.min(36, Math.max(18, Math.round(area / 16000))),
        distance: 112,
        connectionOpacity: 0.52,
        frameInterval: 1000 / 30,
        glow: 4
      };
    }
    if (width <= 900) {
      return {
        count: Math.min(66, Math.max(34, Math.round(area / 13000))),
        distance: 108,
        connectionOpacity: 0.28,
        frameInterval: 1000 / 45,
        glow: 6
      };
    }
    return {
      count: Math.min(110, Math.max(58, Math.round(area / 11000))),
      distance: 132,
      connectionOpacity: 0.2,
      frameInterval: 1000 / 60,
      glow: 8
    };
  }

  function createParticle(profile) {
    const depth = 0.55 + Math.random() * 0.75;
    const angle = Math.random() * Math.PI * 2;
    const speed = (0.09 + Math.random() * 0.17) * depth;
    const highlight = Math.random() > 0.9;

    return {
      x: Math.random() * width,
      y: Math.random() * height,
      vx: Math.cos(angle) * speed,
      vy: Math.sin(angle) * speed,
      radius: (highlight ? 1.65 : 0.65 + Math.random() * 0.8) * depth,
      alpha: highlight ? 0.9 : 0.38 + Math.random() * 0.4,
      depth,
      phase: Math.random() * Math.PI * 2,
      turquoise: Math.random() > 0.72,
      glow: profile.glow * (highlight ? 1.45 : depth)
    };
  }

  function rebuildParticles(profile) {
    particles.length = 0;
    for (let index = 0; index < profile.count; index += 1) {
      particles.push(createParticle(profile));
    }
  }

  function resizeCanvas() {
    const bounds = sizeTarget?.getBoundingClientRect();
    width = Math.max(1, Math.round(bounds?.width || window.innerWidth));
    height = Math.max(1, Math.round(bounds?.height || window.innerHeight));
    pixelRatio = Math.min(window.devicePixelRatio || 1, width <= 480 ? 1.5 : 2);
    canvas.width = Math.round(width * pixelRatio);
    canvas.height = Math.round(height * pixelRatio);
    context.setTransform(pixelRatio, 0, 0, pixelRatio, 0, 0);

    const profile = performanceProfile();
    connectionDistance = profile.distance;
    connectionOpacity = profile.connectionOpacity;
    targetFrameInterval = profile.frameInterval;
    rebuildParticles(profile);
    render(0, false);
  }

  function updateParticles(time) {
    for (let index = 0; index < particles.length; index += 1) {
      const particle = particles[index];
      const drift = Math.sin(time * 0.00022 + particle.phase) * 0.025 * particle.depth;
      particle.x += particle.vx + drift;
      particle.y += particle.vy + drift * 0.55;

      if (particle.x <= 0) {
        particle.x = 0;
        particle.vx = Math.abs(particle.vx);
      } else if (particle.x >= width) {
        particle.x = width;
        particle.vx = -Math.abs(particle.vx);
      }
      if (particle.y <= 0) {
        particle.y = 0;
        particle.vy = Math.abs(particle.vy);
      } else if (particle.y >= height) {
        particle.y = height;
        particle.vy = -Math.abs(particle.vy);
      }
    }
  }

  function drawConnections() {
    const maximumDistanceSquared = connectionDistance * connectionDistance;
    context.shadowBlur = 0;
    context.lineWidth = 0.65;

    for (let first = 0; first < particles.length; first += 1) {
      const particleA = particles[first];
      for (let second = first + 1; second < particles.length; second += 1) {
        const particleB = particles[second];
        const deltaX = particleA.x - particleB.x;
        const deltaY = particleA.y - particleB.y;
        const distanceSquared = deltaX * deltaX + deltaY * deltaY;
        if (distanceSquared > maximumDistanceSquared) continue;

        const proximity = 1 - Math.sqrt(distanceSquared) / connectionDistance;
        const depth = Math.min(particleA.depth, particleB.depth);
        context.strokeStyle = `rgba(69, 211, 235, ${proximity * connectionOpacity * depth})`;
        context.beginPath();
        context.moveTo(particleA.x, particleA.y);
        context.lineTo(particleB.x, particleB.y);
        context.stroke();
      }
    }
  }

  function drawParticles() {
    for (let index = 0; index < particles.length; index += 1) {
      const particle = particles[index];
      const color = particle.turquoise ? '87, 236, 210' : '85, 221, 255';
      context.fillStyle = `rgba(${color}, ${particle.alpha})`;
      context.shadowColor = `rgba(${color}, 0.72)`;
      context.shadowBlur = particle.glow;
      context.beginPath();
      context.arc(particle.x, particle.y, particle.radius, 0, Math.PI * 2);
      context.fill();
    }
    context.shadowBlur = 0;
  }

  function render(time, update = true) {
    context.clearRect(0, 0, width, height);
    if (update) updateParticles(time);
    drawConnections();
    drawParticles();
  }

  function animate(time) {
    animationFrame = null;
    if (document.hidden || motionIsReduced()) return;

    if (time - lastFrameTime >= targetFrameInterval) {
      render(time);
      lastFrameTime = time;
    }
    animationFrame = window.requestAnimationFrame(animate);
  }

  function startAnimation() {
    if (animationFrame !== null || document.hidden || motionIsReduced()) return;
    lastFrameTime = 0;
    animationFrame = window.requestAnimationFrame(animate);
  }

  function stopAnimation() {
    if (animationFrame === null) return;
    window.cancelAnimationFrame(animationFrame);
    animationFrame = null;
  }

  function handleVisibilityChange() {
    if (document.hidden) stopAnimation();
    else startAnimation();
  }

  function handleMotionPreference() {
    const isReduced = motionIsReduced();
    if (isReduced === motionWasReduced) return;
    motionWasReduced = isReduced;
    stopAnimation();
    render(0, false);
    startAnimation();
  }

  function handleResize() {
    if (resizeFrame !== null) return;
    resizeFrame = window.requestAnimationFrame(() => {
      resizeFrame = null;
      resizeCanvas();
    });
  }

  resizeCanvas();
  motionWasReduced = motionIsReduced();
  startAnimation();
  if (sizeTarget && 'ResizeObserver' in window) {
    sizeObserver = new ResizeObserver(handleResize);
    sizeObserver.observe(sizeTarget);
  }
  window.addEventListener('resize', handleResize, { passive: true });
  document.addEventListener('visibilitychange', handleVisibilityChange);
  reducedMotion.addEventListener('change', handleMotionPreference);
  new MutationObserver(handleMotionPreference).observe(document.body, { attributes: true, attributeFilter: ['class'] });
  window.addEventListener('pagehide', stopAnimation);
  window.addEventListener('pageshow', startAnimation);
})();
