import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';

/**
 * The AI feedback for the review level this reviewer is at.
 */
export default function AiFeedback({ status }) {
    if (status === 'Generated') return null;

    return (
        <Card className="gap-3">
            <CardHeader>
                <CardTitle className="text-sm font-semibold">AI Feedback</CardTitle>
            </CardHeader>
            <CardContent className="text-[13px] text-muted-foreground">No AI feedback for this document.</CardContent>
        </Card>
    );
}
