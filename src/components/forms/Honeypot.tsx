import { forwardRef, type InputHTMLAttributes } from "react";

/**
 * Champ piège anti-spam : invisible et inaccessible au clavier, il n'est rempli
 * que par les robots. Le serveur ignore toute soumission où il est renseigné.
 * À placer en dernier enfant du formulaire (aucun impact sur la mise en page).
 */
const Honeypot = forwardRef<HTMLInputElement, InputHTMLAttributes<HTMLInputElement>>((props, ref) => (
  <input
    ref={ref}
    type="text"
    name="website"
    tabIndex={-1}
    autoComplete="off"
    aria-hidden="true"
    style={{ position: "absolute", left: "-9999px", width: 1, height: 1, opacity: 0 }}
    {...props}
  />
));
Honeypot.displayName = "Honeypot";

export default Honeypot;
