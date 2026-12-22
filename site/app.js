/* 在下官网 · 极简交互，不引第三方库 */
(function () {
  'use strict';

  // 顶部导航：滚动后加深边界
  const header = document.getElementById('top');
  const onScroll = () => {
    if (!header) return;
    header.style.boxShadow = window.scrollY > 8 ? '0 4px 20px rgba(20,44,90,.06)' : 'none';
  };
  window.addEventListener('scroll', onScroll, { passive: true });
  onScroll();

  // FAQ 手风琴：一次只开一个，避免页面被撑太长
  const items = document.querySelectorAll('.faq details');
  items.forEach((d) => {
    d.addEventListener('toggle', () => {
      if (!d.open) return;
      items.forEach((o) => { if (o !== d) o.open = false; });
    });
  });

  // 首屏图片进场
  const shot = document.querySelector('.hero-shot');
  if (shot && 'IntersectionObserver' in window) {
    shot.style.opacity = '0';
    shot.style.transform = 'translateY(24px)';
    shot.style.transition = 'opacity .7s ease, transform .7s cubic-bezier(.16,1,.3,1)';
    const io = new IntersectionObserver((es) => {
      es.forEach((e) => {
        if (e.isIntersecting) {
          shot.style.opacity = '1';
          shot.style.transform = 'translateY(0)';
          io.disconnect();
        }
      });
    }, { threshold: .12 });
    io.observe(shot);
  }
})();
