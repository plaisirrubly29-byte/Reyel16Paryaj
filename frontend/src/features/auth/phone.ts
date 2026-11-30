/** Longueur d'un numéro tapé avec l'indicatif : « 509 » + 8 chiffres. */
const WITH_COUNTRY_CODE = 11;

/**
 * Numéro local haïtien (8 chiffres) à partir d'une saisie libre : ne garde que les chiffres,
 * retire l'indicatif "509" s'il a été tapé ou collé devant (ex. "+509 34 12 34 56" → "34123456").
 * Miroir exact de la normalisation du serveur (PhoneNumber::normalize), sans couper : un numéro trop long
 * ou trop court arrive tel quel au serveur, qui répond « 8 chiffres » au lieu d'un compte inconnu.
 * À appliquer à l'envoi, pas pendant la frappe (voir phoneInput).
 */
export function digitsOnly(value: string): string {
  const digits = value.replace(/\D+/g, '');
  const local = digits.length === WITH_COUNTRY_CODE && digits.startsWith('509') ? digits.slice(3) : digits;
  return local;
}

/**
 * Valeur du champ pendant la frappe : chiffres seulement, 11 au plus. Le numéro n'est pas coupé à
 * 8 chiffres ici : un joueur qui tape « 509 » avant son numéro, chiffre par chiffre, doit pouvoir
 * aller jusqu'au bout (coupé à 8, « 50936050310 » devenait « 50936050 », un compte inconnu).
 * Un numéro collé ou fini avec l'indicatif est ramené tout de suite aux 8 chiffres locaux.
 */
export function phoneInput(value: string): string {
  const digits = value.replace(/\D+/g, '').slice(0, WITH_COUNTRY_CODE);
  return digits.length === WITH_COUNTRY_CODE && digits.startsWith('509') ? digits.slice(3) : digits;
}
