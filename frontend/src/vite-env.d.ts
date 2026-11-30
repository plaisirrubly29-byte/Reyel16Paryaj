/// <reference types="vite/client" />

interface ImportMetaEnv {
  /** Sous-domaine de l'administration (ex. bo.reyel16paryaj.com) ; vide : un seul site. */
  readonly VITE_ADMIN_HOST?: string;
}
