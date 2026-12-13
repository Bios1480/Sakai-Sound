const routes = new Set(["/", "/discover", "/explore", "/library", "/favorites", "/playlists", "/uploads", "/albums", "/history", "/settings"]);

export class Router extends EventTarget {
  constructor() {
    super();
    window.addEventListener("hashchange", () => this.emitRoute());
  }

  get route() {
    const path = window.location.hash.slice(1) || "/";
    return routes.has(path) ? path : "/";
  }

  navigate(path) {
    const normalized = routes.has(path) ? path : "/";
    if (this.route === normalized) this.emitRoute();
    else window.location.hash = normalized;
  }

  emitRoute() {
    this.dispatchEvent(new CustomEvent("change", { detail: this.route }));
  }
}
