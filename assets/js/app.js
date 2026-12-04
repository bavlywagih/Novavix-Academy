(function ($) {
    "use strict";

    var root = document.documentElement;
    var THEME_KEY = "nv-theme";

    function currentTheme() {
        return root.getAttribute("data-bs-theme") === "light" ? "light" : "dark";
    }

    function syncControls() {
        var button = document.querySelector("[data-theme-toggle]");
        var meta = document.querySelector('meta[name="theme-color"]');
        var isLight = currentTheme() === "light";

        if (meta) {
            meta.setAttribute("content", isLight ? "#f6f7fc" : "#060912");
        }

        if (!button) {
            return;
        }

        var label = isLight
            ? button.getAttribute("data-label-dark")
            : button.getAttribute("data-label-light");

        if (label) {
            button.setAttribute("aria-label", label);
            button.setAttribute("title", label);
        }

        button.setAttribute("aria-pressed", isLight ? "true" : "false");
    }

    function applyTheme(theme) {
        root.setAttribute("data-bs-theme", theme);
        root.style.colorScheme = theme;

        try {
            localStorage.setItem(THEME_KEY, theme);
        } catch (e) {
            /* Storage can be blocked; the theme still applies for this view. */
        }

        syncControls();
    }

    $(function () {
        syncControls();

        $("[data-theme-toggle]").on("click", function () {
            applyTheme(currentTheme() === "dark" ? "light" : "dark");
        });

        // Close the mobile menu after choosing an in-page destination.
        $(".mobile-link").on("click", function () {
            var panel = document.getElementById("nvNav");

            if (panel && panel.classList.contains("show") && window.bootstrap && window.bootstrap.Collapse) {
                window.bootstrap.Collapse.getOrCreateInstance(panel, { toggle: false }).hide();
            }
        });
    });
})(window.jQuery);
