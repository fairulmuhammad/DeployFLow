import type { ComponentProps } from 'react';
import Button from './Button';

/**
 * Backwards-compatible primary button. New code should use `Button`
 * with an explicit variant (`primary`, `secondary`, `danger`, `ghost`).
 */
export default function PrimaryButton({ className = '', ...props }: ComponentProps<'button'>) {
    return <Button {...props} variant="primary" className={className} />;
}
