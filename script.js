(() => {
  const WHATSAPP_NUMBER = "5544991061557";

  // 1. Sticky header state on scroll
  const header = document.querySelector(".site-header");
  const onScroll = () => {
    if (!header) return;
    header.classList.toggle("is-scrolled", window.scrollY > 24);
  };
  window.addEventListener("scroll", onScroll, { passive: true });
  onScroll();

  // 2. Mobile navigation drawer
  const menuToggle = document.querySelector(".menu-toggle");
  const mobileNav = document.querySelector(".mobile-nav");
  if (menuToggle && mobileNav) {
    const closeMenu = () => {
      mobileNav.classList.remove("is-open");
      menuToggle.setAttribute("aria-expanded", "false");
      document.body.style.overflow = "";
    };

    menuToggle.addEventListener("click", () => {
      const isOpen = mobileNav.classList.toggle("is-open");
      menuToggle.setAttribute("aria-expanded", String(isOpen));
      document.body.style.overflow = isOpen ? "hidden" : "";
    });

    mobileNav.querySelectorAll("a").forEach((link) => {
      link.addEventListener("click", closeMenu);
    });

    document.addEventListener("keydown", (e) => {
      if (e.key === "Escape" && mobileNav.classList.contains("is-open")) {
        closeMenu();
      }
    });
  }

  // 3. Treatment category filter tabs
  const filterTabs = document.querySelectorAll(".filter-tab");
  const serviceCards = document.querySelectorAll(".service-card");

  filterTabs.forEach((tab) => {
    tab.addEventListener("click", () => {
      const filter = tab.dataset.filter;
      filterTabs.forEach((btn) => btn.setAttribute("aria-pressed", String(btn === tab)));

      serviceCards.forEach((card) => {
        const matches = filter === "all" || card.dataset.category === filter;
        card.classList.toggle("is-hidden", !matches);
      });
    });
  });

  // 4. Quick WhatsApp booking form
  const bookingForm = document.getElementById("whatsapp-booking-form");
  if (bookingForm) {
    bookingForm.addEventListener("submit", (event) => {
      event.preventDefault();
      const name = (document.getElementById("patient-name")?.value || "").trim();
      const treatment = document.getElementById("patient-treatment")?.value || "Avaliação Completa";
      const period = document.getElementById("patient-period")?.value || "Qualquer horário";
      const notes = (document.getElementById("patient-notes")?.value || "").trim();

      const lines = [
        "Olá, equipe Aurevia Odontologia & Estética!",
        name ? `Meu nome é ${name}.` : "",
        `Gostaria de agendar uma avaliação para: *${treatment}*.`,
        `Preferência de período: ${period}.`,
        notes ? `Observação: ${notes}` : "",
        "(Vim pelo site oficial da clínica)"
      ].filter(Boolean);

      const url = `https://wa.me/${WHATSAPP_NUMBER}?text=${encodeURIComponent(lines.join("\n"))}`;
      window.open(url, "_blank", "noopener,noreferrer");
    });
  }

  // 5. Dynamic copyright year
  const yearEl = document.getElementById("current-year");
  if (yearEl) {
    yearEl.textContent = String(new Date().getFullYear());
  }
})();
